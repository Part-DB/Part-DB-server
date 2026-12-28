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
use App\Entity\Base\AbstractDBElement;
use App\Entity\Base\AbstractNamedDBElement;
use App\Entity\Base\AbstractStructuralDBElement;
use App\Entity\LabelSystem\LabelProcessMode;
use App\Entity\LabelSystem\LabelProfile;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\Entity\ProjectSystem\Project;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\Repository\StructuralDBElementRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use function count;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use function is_array;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Psr\Log\LoggerInterface;

/**
 * @see \App\Tests\Services\ImportExportSystem\EntityImporterTest
 */
final readonly class EntityImporter
{

    /**
     * The encodings that are supported by the importer, and that should be autodeceted.
     */
    private const ENCODINGS = ["ASCII", "UTF-8", "ISO-8859-1", "ISO-8859-15", "Windows-1252", "UTF-16", "UTF-32"];

    public function __construct(
        #[Autowire(service: 'serializer.import_export')]
        protected SerializerInterface&DecoderInterface&DenormalizerInterface $serializer,
        protected EntityManagerInterface $em,
        protected ValidatorInterface $validator,
        protected LoggerInterface $logger,
        protected AuthorizationCheckerInterface $authorizationChecker,
        protected TranslatorInterface $translator,
    ) {
    }

    /**
     * Creates many entries at once, based on a (text) list of name.
     * The created entities are not persisted to database yet, so you have to do it yourself.
     * It returns all entities in the hierachy chain (even if they are already persisted).
     *
     * @template T of AbstractNamedDBElement
     * @param string                           $lines      The list of names seperated by \n
     * @param string                           $class_name The name of the class for which the entities should be created
     * @phpstan-param class-string<T> $class_name
     * @param AbstractStructuralDBElement|null $parent     the element which will be used as parent element for new elements
     * @param array                            $errors     an associative array containing all validation errors
     * @param-out  list<array{'entity': object, 'violations': ConstraintViolationListInterface}>  $errors
     *
     * @return AbstractNamedDBElement[] An array containing all valid imported entities (with the type $class_name)
     * @return T[]
     */
    public function massCreation(string $lines, string $class_name, ?AbstractStructuralDBElement $parent = null, array &$errors = []): array
    {
        //Must be evaluated before any entity is modified, as modifications (e.g. of group parents) can change the result
        $permissionContext = $this->getPermissionContext();

        //Try to detect the text encoding of the data and convert it to UTF-8
        $lines = mb_convert_encoding($lines, 'UTF-8', mb_detect_encoding($lines, self::ENCODINGS));

        //Expand every line to a single entry:
        $names = explode("\n", $lines);

        if (!is_a($class_name, AbstractNamedDBElement::class, true)) {
            throw new InvalidArgumentException('$class_name must be a StructuralDBElement type!');
        }
        if ($parent instanceof AbstractStructuralDBElement && !$parent instanceof $class_name) {
            throw new InvalidArgumentException('$parent must have the same type as specified in $class_name!');
        }

        //Ensure that parent is already persisted. Otherwise the getNewEntityFromPath function will not work.
        if ($parent !== null && $parent->getID() === null) {
            throw new InvalidArgumentException('The parent must persisted to database!');
        }

        $repo = $this->em->getRepository($class_name);

        $errors = [];
        //Indexed by the object ID, as elements that already existed or were created by a previous line are returned multiple times.
        //The elements must not be compared by their content, as this fails for the circular references between parents and children.
        $valid_entities = [];
        //Elements without a tree structure are not reused by the repository, so remember them to not create duplicates
        $created_by_name = [];

        $current_parent = $parent;
        $last_element = $parent;
        //We use this array to store all levels of indentation as a stack.
        $indentations = [0];

        foreach ($names as $name) {
            //Skip empty lines (elements must have a name). They have no meaningful indentation, so they must not change the current parent
            if ('' === trim($name)) {
                continue;
            }

            //Count indentation level (whitespace characters at the beginning of the line)
            $identSize = strlen($name) - strlen(ltrim($name));

            //If the line is intended more than the last line, we have a new parent element
            if ($identSize > end($indentations)) {
                $current_parent = $last_element;
                //Add the new indentation level to the stack
                $indentations[] = $identSize;
            }
            while ($identSize < end($indentations)) {
                //If the line is intendet less than the last line, we have to go up in the tree
                $current_parent = $current_parent instanceof AbstractStructuralDBElement ? $current_parent->getParent() : null;
                array_pop($indentations);
            }

            $name = trim($name);

            /** @var AbstractStructuralDBElement $entity */
            //Create new element with given name. Using the function from the repository, to correctly reuse existing elements

            if ($current_parent instanceof AbstractStructuralDBElement) {
                $new_path = $current_parent->getFullPath("->") . '->' . $name;
            } else {
                $new_path = $name;
            }
            //We can only use the getNewEntityFromPath function, if the repository is a StructuralDBElementRepository
            if ($repo instanceof StructuralDBElementRepository) {
                $entities = $repo->getNewEntityFromPath($new_path);
                if ($entities === []) {
                    throw new InvalidArgumentException('getNewEntityFromPath returned an empty array!');
                }
            } else { //Otherwise just create a new entity
                if (isset($created_by_name[$name])) {
                    continue;
                }
                $entity = new $class_name;
                $entity->setName($name);
                $created_by_name[$name] = $entity;
                $entities = [$entity];
            }


            //Validate entity
            foreach ($entities as $entity) {
                $tmp = $this->validator->validate(
                    $entity,
                    null,
                    $entity instanceof Project ? ['Default', 'project_bom'] : null
                );
                $tmp->addAll($this->checkPermissionRelevantFields($entity, $permissionContext));
                //If no error occured, write entry to DB:
                if (0 === count($tmp)) {
                    $valid_entities[spl_object_id($entity)] = $entity;
                } else { //Otherwise log error
                    $errors[] = [
                        'entity' => $entity,
                        'violations' => $tmp,
                    ];
                }
            }

            $last_element = end($entities);
            if ($last_element === false) {
                $last_element = null;
            }
        }

        return array_values($valid_entities);
    }

    /**
     * Import data from a string.
     * @param  string  $data The serialized data which should be imported
     * @param  array  $options The options for the import process
     * @param  array  $errors An array which will be filled with the validation errors, if any occurs during import
     * @param-out array<string, array{'entity': object, 'violations': ConstraintViolationListInterface}> $errors
     * @return array An array containing all valid imported entities
     */
    public function importString(string $data, array $options = [], array &$errors = []): array
    {
        //Must be evaluated before any entity is modified, as modifications (e.g. of group parents) can change the result
        $permissionContext = $this->getPermissionContext();

        //Try to detect the text encoding of the data and convert it to UTF-8
        $data = mb_convert_encoding($data, 'UTF-8', mb_detect_encoding($data, self::ENCODINGS));

        $resolver = new OptionsResolver();
        $this->configureOptions($resolver);
        $options = $resolver->resolve($options);

        if (!is_a($options['class'], AbstractNamedDBElement::class, true)) {
            throw new InvalidArgumentException('$class_name must be an AbstractNamedDBElement type!');
        }

        $groups = ['import']; //We can only import data, that is marked with the group "import"
        //Add group when the children should be preserved
        if ($options['preserve_children']) {
            $groups[] = 'include_children';
        }

        $context = [
            'groups' => $groups,
            'csv_delimiter' => $options['csv_delimiter'],
            'create_unknown_datastructures' => $options['create_unknown_datastructures'],
            'path_delimiter' => $options['path_delimiter'],
            'partdb_import' => true,
            'partdb_import_class' => $options['class'],
        ];

        $decoded = $this->serializer->decode($data, $options['format'], $context);

        //Spreadsheets often contain blank rows, which are no elements. The keys are kept, as they are used in the error messages
        if ($options['format'] === 'csv' && is_array($decoded)) {
            $decoded = array_filter($decoded, static fn (mixed $row): bool => !self::isBlankRow($row));
        }

        //The [] behind class_name denotes that we expect an array.
        $entities = $this->serializer->denormalize($decoded, $options['class'] . '[]', $options['format'], $context);

        //Ensure we have an array of entity elements.
        if (!is_array($entities)) {
            $entities = [$entities];
        }

        //Set the parent of the imported elements to the given options
        foreach ($entities as $entity) {
            if ($entity instanceof AbstractStructuralDBElement) {
                $entity->setParent($options['parent']);
            }
            if ($entity instanceof Part) {
                if ($options['part_category']) {
                    $entity->setCategory($options['part_category']);
                }
                if ($options['part_needs_review']) {
                    $entity->setNeedsReview(true);
                }
            }
        }

        //Validate the entities
        $errors = [];

        //New elements, which the user is not allowed to create, but which the denormalizers have already persisted
        $forbidden = [];

        //Iterate over each $entity write it to DB.
        foreach ($entities as $key => $entity) {
            //Ensure that entity is a NamedDBElement
            if (!$entity instanceof AbstractNamedDBElement) {
                throw new \RuntimeException("Encountered an entity that is not a NamedDBElement!");
            }

            //Validate entity
            $tmp = $this->validator->validate(
                $entity,
                null,
                $entity instanceof Project ? ['Default', 'project_bom'] : null
            );
            $tmp->addAll($this->checkPermissionRelevantFields($entity, $permissionContext));

            $visited = new \SplObjectStorage();
            //Elements passed in by the caller are not created by the import
            foreach ([$options['part_category'], $options['parent']] as $given) {
                if ($given !== null) {
                    $visited->offsetSet($given);
                }
            }
            foreach ($this->findForbiddenNewElements($entity, $options['class'], $visited) as $element) {
                $forbidden[] = $element;
                $tmp->add($this->createCreateViolation($entity, $element));
            }

            if (count($tmp) > 0) { //Log validation errors to global log.
                $name = $entity instanceof AbstractStructuralDBElement ? $entity->getFullPath() : $entity->getName();

                if (trim($name) === '') {
                    $name = 'Row ' . (string) $key;
                }
                //Multiple invalid elements can have the same name, and none of them must be lost
                if (isset($errors[$name])) {
                    $name .= ' (Row ' . $key . ')';
                }

                $errors[$name] = [
                    'violations' => $tmp,
                    'entity' => $entity,
                ];

                //Remove the invalid entity from the array
                unset($entities[$key]);
            }
        }

        //Ensure that the forbidden elements are never written to the database
        foreach ($forbidden as $element) {
            $this->discardEntity($element);
        }

        return $entities;
    }

    /**
     * Returns true if all cells of the given CSV row are empty (or only contain whitespace).
     */
    private static function isBlankRow(mixed $row): bool
    {
        if (is_array($row)) {
            return array_all($row, static fn (mixed $cell): bool => self::isBlankRow($cell));
        }

        return trim((string) $row) === '';
    }

    /**
     * Checks that the imported entity does not set fields, for which the current user lacks the required permission.
     * Importing is otherwise only guarded by the "import" permission, which must not allow privilege escalation (e.g.
     * by putting a new user into the admins group, or by creating a label profile using Twig mode).
     * @param  AbstractNamedDBElement  $entity
     * @param  array{users: bool, groups: bool, twig: bool}  $permissionContext  The result of getPermissionContext()
     * @return ConstraintViolationListInterface
     */
    private function checkPermissionRelevantFields(AbstractNamedDBElement $entity, array $permissionContext): ConstraintViolationListInterface
    {
        $violations = new ConstraintViolationList();

        if ($entity instanceof User && !$permissionContext['users']) {
            if ($entity->getGroup() !== null) {
                $violations->add($this->createPermissionViolation($entity, 'group'));
            }
            if ($entity->getPermissions()->jsonSerialize() !== []) {
                $violations->add($this->createPermissionViolation($entity, 'permissions'));
            }
        }

        if ($entity instanceof Group && !$permissionContext['groups']) {
            //Parent groups, which were newly created during import (e.g. via a path), must be checked too
            $ancestor = $entity->getParent();
            while ($ancestor instanceof Group && $ancestor->getID() === null) {
                $this->checkGroupParent($ancestor, $violations);
                $ancestor = $ancestor->getParent();
            }

            $this->checkGroupParentsRecursively($entity, $violations);
        }

        //Twig mode circumvents the normal permission system, so only users with the permission may create such templates
        if ($entity instanceof LabelProfile && !$permissionContext['twig']
            && $entity->getOptions()->getProcessMode() === LabelProcessMode::TWIG) {
            $violations->add(new ConstraintViolation(
                $this->translator->trans('validator.import.twig_mode_permission_required', [
                    '%name%' => $entity->getName(),
                ], 'validators'),
                null, [], $entity, 'options.process_mode', null
            ));
        }

        return $violations;
    }

    /**
     * Returns all new data structures (categories, suppliers, etc.) referenced by the given entity, which the current
     * user is not allowed to create. Elements of the imported class itself are covered by the import permission.
     * Tags are excluded, as they can be created by everybody who may assign them.
     *
     * @param  class-string  $importClass
     * @param  \SplObjectStorage<object, mixed>  $visited
     * @return AbstractStructuralDBElement[]
     */
    private function findForbiddenNewElements(object $entity, string $importClass, \SplObjectStorage $visited): array
    {
        if ($visited->offsetExists($entity)) {
            return [];
        }
        $visited->offsetSet($entity);

        $forbidden = [];
        if ($entity instanceof AbstractStructuralDBElement && $entity->getID() === null
            && !$entity instanceof $importClass && !$entity instanceof Tag
            && !$this->authorizationChecker->isGranted('create', $entity)) {
            $forbidden[] = $entity;
        }

        $metadata = $this->em->getClassMetadata($entity::class);
        foreach ($metadata->getAssociationNames() as $association) {
            $value = $metadata->getFieldValue($entity, $association);
            foreach (is_iterable($value) ? $value : [$value] as $related) {
                //Existing elements do not get created, so we do not have to look further there
                if ($related instanceof AbstractDBElement && $related->getID() === null) {
                    array_push($forbidden, ...$this->findForbiddenNewElements($related, $importClass, $visited));
                }
            }
        }

        return $forbidden;
    }

    private function createCreateViolation(AbstractNamedDBElement $entity, AbstractStructuralDBElement $element): ConstraintViolation
    {
        $message = $this->translator->trans('validator.import.create_permission_required', [
            '%name%' => $entity->getName(),
            '%element%' => $element->getFullPath(),
        ], 'validators');

        return new ConstraintViolation($message, null, [], $entity, null, null);
    }

    /**
     * Determines whether the current user may edit the permissions of users and groups, and may use Twig mode in labels.
     * @return array{users: bool, groups: bool, twig: bool}
     */
    private function getPermissionContext(): array
    {
        return [
            'users' => $this->authorizationChecker->isGranted('@users.edit_permissions'),
            'groups' => $this->authorizationChecker->isGranted('@groups.edit_permissions'),
            'twig' => $this->authorizationChecker->isGranted('@labels.use_twig'),
        ];
    }

    /**
     * Groups inherit the permissions of their parent group, so changing the parent of a group (or creating a new group
     * below an existing group) is a permission change.
     */
    private function checkGroupParentsRecursively(Group $group, ConstraintViolationList $violations): void
    {
        $this->checkGroupParent($group, $violations);

        foreach ($group->getChildren() as $child) {
            if ($child instanceof Group) {
                $this->checkGroupParentsRecursively($child, $violations);
            }
        }
    }

    private function checkGroupParent(Group $group, ConstraintViolationList $violations): void
    {
        $parent = $group->getParent();

        if ($group->getID() !== null) {
            //Existing group: Only a change of the parent is relevant
            $originalParent = $this->em->getUnitOfWork()->getOriginalEntityData($group)['parent'] ?? null;
            $relevant = $originalParent !== $parent;
        } else {
            //New group: Only relevant if it inherits permissions from an already existing group (new parent groups are checked themselves)
            $relevant = $parent instanceof Group && $parent->getID() !== null;
        }

        if ($relevant) {
            $violations->add($this->createPermissionViolation($group, 'parent'));
        }
    }

    private function createPermissionViolation(AbstractNamedDBElement $entity, string $propertyPath): ConstraintViolation
    {
        $message = $this->translator->trans('validator.import.edit_permissions_required', [
            '%name%' => $entity->getName(),
            '%field%' => $propertyPath,
        ], 'validators');

        return new ConstraintViolation($message, null, [], $entity, $propertyPath, null);
    }

    protected function configureOptions(OptionsResolver $resolver): OptionsResolver
    {
        $resolver->setDefaults([
            'csv_delimiter' => ';', //The separator to use when importing csv files
            'format' => 'json', //The format of the file that should be imported
            'class' => AbstractNamedDBElement::class,
            'preserve_children' => true,
            'parent' => null, //The parent element to which the imported elements should be added
            'abort_on_validation_error' => true,
            'part_category' => null,
            'part_needs_review' => false, //If true, the imported parts will be marked as "needs review", otherwise the value from the file will be used
            'create_unknown_datastructures' => true, //If true, unknown datastructures (categories, footprints, etc.) will be created on the fly
            'path_delimiter' => '->', //The delimiter used to separate the path elements in the name of a structural element
        ]);

        $resolver->setAllowedValues('format', ['csv', 'json', 'xml', 'yaml', 'xlsx', 'xls']);
        $resolver->setAllowedTypes('csv_delimiter', 'string');
        $resolver->setAllowedTypes('preserve_children', 'bool');
        $resolver->setAllowedTypes('class', 'string');
        $resolver->setAllowedTypes('part_category', [Category::class, 'null']);
        $resolver->setAllowedTypes('part_needs_review', 'bool');

        return $resolver;
    }

    /**
     * Reverts all changes to the given entity (and newly created children), so that they are not written to DB on the next flush.
     */
    private function discardEntity(object $entity): void
    {
        if ($entity instanceof AbstractStructuralDBElement) {
            foreach ($entity->getChildren() as $child) {
                if ($child->getID() === null) {
                    $this->discardEntity($child);
                }
            }

            //Remove new elements from the (in-memory) children collection of their parent, otherwise doctrine finds them on flush
            if ($entity->getID() === null) {
                $entity->getParent()?->getChildren()->removeElement($entity);
            }
        }

        if (!$this->em->contains($entity)) {
            return;
        }

        if ($entity instanceof AbstractNamedDBElement && $entity->getID() !== null) {
            $this->em->refresh($entity);
        } else {
            $this->em->detach($entity);
        }
    }

    private function persistRecursively(AbstractStructuralDBElement $entity): void
    {
        $this->em->persist($entity);
        foreach ($entity->getChildren() as $child) {
            $this->persistRecursively($child);
        }
    }

    /**
     * This method deserializes the given file and writes the entities to the database (and flush the db).
     * The imported elements will be checked (validated) before written to database.
     *
     * @param File   $file       the file that should be used for importing
     * @param array  $options    options for the import process
     * @param-out AbstractNamedDBElement[]  $entities  The imported entities are returned in this array
     *
     * @return array<string, array{'entity': object, 'violations': ConstraintViolationListInterface}> An associative array containing an ConstraintViolationList and the entity name as key are returned,
     *               if an error happened during validation. When everything was successfully, the array should be empty.
     */
    public function importFileAndPersistToDB(File $file, array $options = [], array &$entities = []): array
    {
        $options = $this->configureOptions(new OptionsResolver())->resolve($options);

        $errors = [];
        $entities = $this->importFile($file, $options, $errors);

        //When we should abort on validation error, do nothing and return the errors
        if (!empty($errors) && $options['abort_on_validation_error']) {
            return $errors;
        }

        //Ensure that rejected entities are not written to DB by the flush below. They might already be managed by doctrine
        //(e.g. existing elements, which were modified, or new elements persisted by the denormalizers during import)
        foreach ($errors as ['entity' => $rejected]) {
            $this->discardEntity($rejected);
        }

        //Iterate over each $entity write it to DB (the invalid entities were already filtered out).
        foreach ($entities as $entity) {
            if ($entity instanceof AbstractStructuralDBElement) {
                $this->persistRecursively($entity);
            } else {
                $this->em->persist($entity);
            }
        }

        //Save changes to database, when no error happened, or we should continue on error.
        $this->em->flush();

        return $errors;
    }

    /**
     * This method converts (deserialize) a (uploaded) file to an array of entities with the given class.
     * The imported elements are not persisted to database yet, so you have to do it yourself.
     *
     * @param File   $file       the file that should be used for importing
     * @param array  $options    options for the import process
     * @param-out  array<string, array{'entity': object, 'violations': ConstraintViolationListInterface}>  $errors
     *
     * @return AbstractNamedDBElement[] an array containing the deserialized elements
     */
    public function importFile(File $file, array $options = [], array &$errors = []): array
    {
        $resolver = new OptionsResolver();
        $this->configureOptions($resolver);
        $options = $resolver->resolve($options);

        if (in_array($options['format'], ['xlsx', 'xls'], true)) {
            $this->logger->info('Converting Excel file to CSV', [
                'filename' => $file->getFilename(),
                'format' => $options['format'],
                'delimiter' => $options['csv_delimiter']
            ]);

            $csvData = $this->convertExcelToCsv($file, $options['csv_delimiter']);
            $options['format'] = 'csv';

            $this->logger->debug('Excel to CSV conversion completed', [
                'csv_length' => strlen($csvData),
                'csv_lines' => substr_count($csvData, "\n") + 1
            ]);

            // Log the converted CSV for debugging (first 1000 characters)
            $this->logger->debug('Converted CSV preview', [
                'csv_preview' => substr($csvData, 0, 1000) . (strlen($csvData) > 1000 ? '...' : '')
            ]);

            return $this->importString($csvData, $options, $errors);
        }

        return $this->importString($file->getContent(), $options, $errors);
    }


    /**
     * Determines the format to import based on the file extension.
     * @param  string  $extension The file extension to use
     * @return string The format to use (json, xml, csv, yaml), or null if the extension is unknown
     */
    public function determineFormat(string $extension): ?string
    {
        //Convert the extension to lower case
        $extension = strtolower($extension);

        return match ($extension) {
            'json' => 'json',
            'xml' => 'xml',
            'csv', 'tsv' => 'csv',
            'yaml', 'yml' => 'yaml',
            'xlsx' => 'xlsx',
            'xls' => 'xls',
            default => null,
        };
    }

    /**
     * Converts Excel file to CSV format using PhpSpreadsheet.
     *
     * @param File   $file      The Excel file to convert
     * @param string $delimiter The CSV delimiter to use
     *
     * @return string The CSV data as string
     */
    protected function convertExcelToCsv(File $file, string $delimiter = ';'): string
    {
        try {
            $this->logger->debug('Loading Excel file', ['path' => $file->getPathname()]);
            $spreadsheet = IOFactory::load($file->getPathname());
            $worksheet = $spreadsheet->getActiveSheet();

            $csvData = [];
            $highestRow = $worksheet->getHighestRow();
            $highestColumn = $worksheet->getHighestColumn();

            $this->logger->debug('Excel file dimensions', [
                'rows' => $highestRow,
                'columns_detected' => $highestColumn,
                'worksheet_title' => $worksheet->getTitle()
            ]);

            $highestColumnIndex = Coordinate::columnIndexFromString($highestColumn);

            for ($row = 1; $row <= $highestRow; $row++) {
                $rowData = [];

                // Read all columns using numeric index
                for ($colIndex = 1; $colIndex <= $highestColumnIndex; $colIndex++) {
                    $col = Coordinate::stringFromColumnIndex($colIndex);
                    try {
                        $cellValue = $worksheet->getCell("{$col}{$row}")->getCalculatedValue();
                        //PHP would convert false to an empty string, which means that the value is not set
                        $rowData[] = is_bool($cellValue) ? (int) $cellValue : ($cellValue ?? '');

                    } catch (\Exception $e) {
                        $this->logger->warning('Error reading cell value', [
                            'cell' => "{$col}{$row}",
                            'error' => $e->getMessage()
                        ]);
                        $rowData[] = '';
                    }
                }

                $csvRow = implode($delimiter, array_map(static function ($value) use ($delimiter) {
                    $value = (string) $value;
                    if (str_contains($value, $delimiter) || str_contains($value, '"') || str_contains($value, "\n")) {
                        return '"' . str_replace('"', '""', $value) . '"';
                    }
                    return $value;
                }, $rowData));

                $csvData[] = $csvRow;

                // Log first few rows for debugging
                if ($row <= 3) {
                    $this->logger->debug("Row {$row} converted", [
                        'original_data' => $rowData,
                        'csv_row' => $csvRow,
                        'first_cell_raw' => $worksheet->getCell("A{$row}")->getValue(),
                        'first_cell_calculated' => $worksheet->getCell("A{$row}")->getCalculatedValue()
                    ]);
                }
            }

            $result = implode("\n", $csvData);

            $this->logger->info('Excel to CSV conversion successful', [
                'total_rows' => count($csvData),
                'total_characters' => strlen($result)
            ]);

            return $result;

        } catch (\Exception $e) {
            $this->logger->error('Failed to convert Excel to CSV', [
                'file' => $file->getFilename(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }
}
