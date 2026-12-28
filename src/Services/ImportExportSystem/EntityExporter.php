<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Services\ImportExportSystem;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use App\Entity\Base\AbstractNamedDBElement;
use App\Entity\Base\AbstractStructuralDBElement;
use App\Helpers\FilenameSanatizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\OptionsResolver\OptionsResolver;
use InvalidArgumentException;
use Symfony\Component\Serializer\Exception\CircularReferenceException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use function is_array;
use ReflectionClass;
use ReflectionException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Writer\Xls;

/**
 * Use this class to export an entity to multiple file formats.
 * @see \App\Tests\Services\ImportExportSystem\EntityExporterTest
 */
final readonly class EntityExporter
{
    /** The fields containing a BigDecimal, which is normalized to a string */
    private const DECIMAL_FIELDS = ['price', 'shipping_costs', 'exchange_rate'];

    public function __construct(
        #[Autowire(service: 'serializer.import_export')]
        protected SerializerInterface&NormalizerInterface&EncoderInterface $serializer,
    ) {
    }

    protected function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('format', 'csv');
        $resolver->setAllowedValues('format', ['csv', 'json', 'xml', 'yaml', 'xlsx', 'xls']);

        $resolver->setDefault('csv_delimiter', ';');
        $resolver->setAllowedTypes('csv_delimiter', 'string');

        //Prefix values starting with formula characters (=, +, -, @, ...) with a ' in CSV exports, so that spreadsheet
        //software does not evaluate them as formulas. This changes the data, so it is optional.
        $resolver->setDefault('csv_escape_formulas', false);
        $resolver->setAllowedTypes('csv_escape_formulas', 'bool');

        $resolver->setDefault('level', 'extended');
        $resolver->setAllowedValues('level', ['simple', 'extended', 'full']);

        $resolver->setDefault('include_children', false);
        $resolver->setAllowedTypes('include_children', 'bool');
    }

    /**
     * Export the given entities using the given options.
     * @param AbstractNamedDBElement|AbstractNamedDBElement[] $entities The data to export
     * @param  array  $options The options to use for exporting
     * @return string The serialized data
     */
    public function exportEntities(AbstractNamedDBElement|array $entities, array $options): string
    {
        if (!is_array($entities)) {
            $entities = [$entities];
        }

        //Ensure that all entities are of type AbstractNamedDBElement
        foreach ($entities as $entity) {
            if (!$entity instanceof AbstractNamedDBElement) {
                throw new InvalidArgumentException('All entities must be of type AbstractNamedDBElement!');
            }
        }

        $resolver = new OptionsResolver();
        $this->configureOptions($resolver);

        $options = $resolver->resolve($options);

        //Handle Excel formats by converting from CSV
        if (in_array($options['format'], ['xlsx', 'xls'], true)) {
            return $this->exportToExcel($entities, $options);
        }

        //If include children is set, then we need to add the include_children group
        $groups = [$options['level']];
        if ($options['include_children']) {
            $groups[] = 'include_children';
        }

        return $this->serializer->serialize(
            $entities,
            $options['format'],
            [
                'groups' => $groups,
                'as_collection' => true,
                'csv_delimiter' => $options['csv_delimiter'],
                CsvEncoder::ESCAPE_FORMULAS_KEY => $options['csv_escape_formulas'],
                'xml_root_node_name' => 'PartDBExport',
                'partdb_export' => true,
                    //Handle circular references
                AbstractNormalizer::CIRCULAR_REFERENCE_HANDLER => $this->handleCircularReference(...),
            ]
        );
    }

    private function handleCircularReference(object $object): string
    {
        if ($object instanceof AbstractStructuralDBElement) {
            return $object->getFullPath("->");
        } elseif ($object instanceof AbstractNamedDBElement) {
            return $object->getName();
        } elseif ($object instanceof \Stringable) {
            return $object->__toString();
        }

        throw new CircularReferenceException('Circular reference detected for object of type ' . get_class($object));
    }

    /**
     * Returns the CSV columns of the given normalized entity which contain numbers.
     * @param array<string|int, mixed> $data
     * @return array<string, true> The names of the columns (in the same form as in the header of the CSV) as keys
     */
    private function findNumericColumns(array $data, string $prefix = ''): array
    {
        $columns = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $columns += $this->findNumericColumns($value, $prefix . $key . '.');
            } elseif (is_int($value) || is_float($value) || is_bool($value)
                || in_array($key, self::DECIMAL_FIELDS, true)) {
                $columns[$prefix . $key] = true;
            }
        }

        return $columns;
    }

    /**
     * Exports entities to Excel format (xlsx or xls).
     *
     * @param AbstractNamedDBElement[] $entities The entities to export
     * @param array                    $options  The export options
     *
     * @return string The Excel file content as binary string
     */
    protected function exportToExcel(array $entities, array $options): string
    {
        //First get CSV data using existing serializer
        $groups = [$options['level']];
        if ($options['include_children']) {
            $groups[] = 'include_children';
        }

        $context = [
            'groups' => $groups,
            'as_collection' => true,
            'csv_delimiter' => $options['csv_delimiter'],
            'partdb_export' => true,
            AbstractNormalizer::CIRCULAR_REFERENCE_HANDLER => $this->handleCircularReference(...),
        ];

        $data = $this->serializer->normalize($entities, 'csv', $context);
        //The CSV does not contain the types anymore, so remember which cells are numbers
        $numericColumns = array_map($this->findNumericColumns(...), array_values($data));

        $csvData = $this->serializer->encode($data, 'csv', $context);

        //Convert CSV to Excel
        $spreadsheet = new Spreadsheet();
        $worksheet = $spreadsheet->getActiveSheet();

        //Read the CSV from a stream, as values can contain line breaks inside quotes, which would be split into separate rows otherwise
        $csvStream = fopen('php://temp', 'r+b');
        fwrite($csvStream, $csvData);
        rewind($csvStream);

        $rowIndex = 1;
        $header = null;
        $entityIndex = -1;

        while (($columns = fgetcsv($csvStream, null, $options['csv_delimiter'], '"', '')) !== false) {
            $header ??= $columns;
            $numeric = $numericColumns[$entityIndex++] ?? [];

            if (count($columns) === 1 && trim((string) $columns[0]) === '') {
                continue;
            }

            $colIndex = 1;

            foreach ($columns as $key => $column) {
                $cellCoordinate = Coordinate::stringFromColumnIndex($colIndex) . $rowIndex;
                //Texts which look like a number (e.g. the name "0603") must stay a text, otherwise Excel changes them to 603
                if (isset($numeric[$header[$key]]) && is_numeric($column)) {
                    $worksheet->setCellValueExplicit($cellCoordinate, $column, DataType::TYPE_NUMERIC);
                } else {
                    $worksheet->setCellValueExplicit($cellCoordinate, $column, DataType::TYPE_STRING);
                }
                $colIndex++;
            }
            $rowIndex++;
        }

        fclose($csvStream);

        //Save to memory stream
        $writer = $options['format'] === 'xlsx' ? new Xlsx($spreadsheet) : new Xls($spreadsheet);

        $memFile = fopen("php://temp", 'r+b');
        $writer->save($memFile);
        rewind($memFile);
        $content = stream_get_contents($memFile);
        fclose($memFile);

        if ($content === false) {
            throw new \RuntimeException('Failed to read Excel content from memory stream.');
        }

        return $content;
    }

    /**
     * Exports an Entity or an array of entities to multiple file formats.
     *
     * @param Request                         $request the request that should be used for option resolving
     * @param AbstractNamedDBElement|object[] $entities
     *
     * @return Response the generated response containing the exported data
     *
     * @throws ReflectionException
     */
    public function exportEntityFromRequest(AbstractNamedDBElement|array $entities, Request $request): Response
    {
        $format = $request->query->get('format') ?? $request->request->get('format') ?? 'json';

        $options = [
            //csv_escaped is a CSV export with escaped formulas, which can be safely opened in spreadsheet software
            'format' => $format === 'csv_escaped' ? 'csv' : $format,
            'level' => $request->query->get('level') ?? $request->request->get('level') ?? 'extended',
            'include_children' => $request->request->getBoolean('include_children'),
            'csv_escape_formulas' => $format === 'csv_escaped',
        ];

        if (!is_array($entities)) {
            $entities = [$entities];
        }

        //Do the serialization with the given options
        $serialized_data = $this->exportEntities($entities, $options);

        $response = new Response($serialized_data);

        //Resolve the format
        $optionsResolver = new OptionsResolver();
        $this->configureOptions($optionsResolver);
        $options = $optionsResolver->resolve($options);

        //Determine the content type for the response

        //Try to use better content types based on the format
        $format = $options['format'];
        $content_type = match ($format) {
            'xml' => 'application/xml',
            'json' => 'application/json',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            default => 'text/plain',
        };
        $response->headers->set('Content-Type', $content_type);

        //If view option is not specified, then download the file.
        if (!$request->query->get('view')) {

            //Determine the filename
            //When we only have one entity, then we can use the name of the entity
            if (count($entities) === 1) {
                $entity_name = $entities[0]->getName();
            } else {
                //Use the class name of the first element for the filename otherwise
                $reflection = new ReflectionClass($entities[0]);
                $entity_name = $reflection->getShortName();
            }

            $level = $options['level'];

            $filename = "export_{$entity_name}_{$level}.{$format}";

            //Sanitize the filename
            $filename = FilenameSanatizer::sanitizeFilename($filename);

            //Remove percent for fallback
            $fallback = str_replace("%", "_", $filename);

            // Create the disposition of the file
            $disposition = $response->headers->makeDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                $filename,
                $fallback,
            );
            // Set the content disposition
            $response->headers->set('Content-Disposition', $disposition);
        }

        return $response;
    }
}
