<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);


namespace App\Services\EDA;

use App\Entity\Attachments\Attachment;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartCustomState;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\Parts\Tag;
use App\Entity\PriceInformations\Orderdetail;
use App\Services\Cache\ElementCacheTagGenerator;
use App\Services\EntityURLGenerator;
use App\Services\Trees\NodesListBuilder;
use App\Settings\MiscSettings\KiCadEDASettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class KiCadHelper
{
    /** @var array<class-string> All entity types that are read by getKiCADPart(), or that can change the visibility of a part */
    private const PART_DEPENDENCIES = [
        Category::class,
        Part::class,
        Footprint::class,
        PartLot::class,
        StorageLocation::class,
        Orderdetail::class,
        Supplier::class,
        Manufacturer::class,
        PartParameter::class,
        PartAttachment::class,
        AttachmentType::class,
        MeasurementUnit::class,
        PartCustomState::class,
        Tag::class,
    ];

    /** @var string[] Fields with a special meaning in KiCad, which compares their names case-insensitively */
    private const KICAD_FIELDS = ['footprint', 'reference', 'value', 'keywords', 'datasheet', 'description'];

    /** @var string[] Lowercase texts in the name of an attachment (or its type), which identify it as datasheet */
    private const DATASHEET_NAMES = [
        'datasheet', 'data sheet',
        'datenblatt', 'datenblätter', //German
        'fiche technique', 'fiches techniques', //French
        'hoja de datos', 'hojas de datos', //Spanish
        'scheda tecnica', 'schede tecniche', //Italian
        'datablad', //Danish, Dutch and Swedish
        'karta katalogowa', 'karty katalogowe', //Polish
        'katalogový list', 'katalogové listy', //Czech
        'adatlap', //Hungarian
        'даташит', 'техническое описание', //Russian
        'データシート', //Japanese
        '数据手册', '数据表', '规格书', //Chinese
    ];

    /** @var int The maximum level of the shown categories. 0 Means only the top level categories are shown. -1 means only a single one containing */
    private int $category_depth;

    /** @var bool Whether to resolve actual datasheet PDF URLs (true) or use Part-DB page links (false) */
    private bool $datasheetAsPdf;

    public function __construct(
        private NodesListBuilder $nodesListBuilder,
        private TagAwareCacheInterface $kicadCache,
        private EntityManagerInterface $em,
        private ElementCacheTagGenerator $tagGenerator,
        private UrlGeneratorInterface $urlGenerator,
        private EntityURLGenerator $entityURLGenerator,
        private TranslatorInterface $translator,
        private KiCadEDASettings $kiCadEDASettings,
    ) {
        $this->category_depth = $kiCadEDASettings->categoryDepth;
        $this->datasheetAsPdf = $kiCadEDASettings->datasheetAsPdf ?? true;
    }

    /**
     * Returns an array of objects containing all categories in the database in the format required by KiCAD.
     * The categories are flattened and sorted by their full path.
     * Categories, which contain no parts, are filtered out.
     * The result is cached for performance and invalidated on category changes.
     * @return array
     */
    public function getCategories(): array
    {
        return $this->kicadCache->get('kicad_categories_' . $this->category_depth, function (ItemInterface $item) {
            //Invalidate the cache on category changes
            $secure_class_name = $this->tagGenerator->getElementTypeCacheTag(Category::class);
            $item->tag($secure_class_name);

            //Invalidate the cache on part changes (as the visibility depends on parts, and the parts can change)
            $secure_class_name = $this->tagGenerator->getElementTypeCacheTag(Part::class);
            $item->tag($secure_class_name);

            //The visibility of parts can also change based on their footprint
            $item->tag($this->tagGenerator->getElementTypeCacheTag(Footprint::class));

            //If the category depth is smaller than 0, create only one dummy category
            if ($this->category_depth < 0) {
                return [
                    [
                        'id' => '0',
                        'name' => 'Part-DB',
                    ]
                ];
            }

            //Otherwise just get the categories and filter them

            $categories = $this->nodesListBuilder->typeToNodesList(Category::class);
            $repo = $this->em->getRepository(Category::class);
            $result = [];
            foreach ($categories as $category) {
                //Skip invisible categories
                if ($category->getEdaInfo()->getVisibility() === false) {
                    continue;
                }

                //Skip categories with a depth greater than the configured one
                if ($category->getLevel() > $this->category_depth) {
                    continue;
                }

                //Ensure that the category contains parts
                //For the last level, we need to use a recursive query, otherwise we can use a simple query
                /** @var Category $category */
                $parts_count = $category->getLevel() >= $this->category_depth ? $repo->getPartsCountRecursive($category) : $repo->getPartsCount($category);

                if ($parts_count < 1) {
                    continue;
                }

                //Check if the category should be visible
                if (!$this->shouldCategoryBeVisible($category)) {
                    continue;
                }

                //Format the category for KiCAD
                // Use the category comment as description if available, otherwise use the Part-DB URL
                $description = $category->getComment();
                if ($description === null || $description === '') {
                    $description = $this->entityURLGenerator->listPartsURL($category);
                }

                $result[] = [
                    'id' => (string)$category->getId(),
                    'name' => $category->getFullPath('/'),
                    'description' => $description,
                ];
            }

            return $result;
        });
    }

    /**
     * Returns an array of objects containing all parts for the given category in the format required by KiCAD.
     * The result is cached for performance and invalidated on changes of all elements it depends on.
     * @param  Category|null  $category
     * @return array
     */
    public function getCategoryParts(?Category $category): array
    {
        // Settings fingerprint keeps cached responses from surviving settings changes
        // (tag-based invalidation only fires on changes of entities)
        $cacheKey = 'kicad_category_parts_'.($category?->getID() ?? 0) . '_' . $this->category_depth
            . '_' . $this->edaSettingsFingerprint()
            //The parts contain absolute URLs, which depend on the address (and locale) used for the request
            . '_' . hash('xxh3', $this->urlGenerator->generate('part_info', ['id' => 0], UrlGeneratorInterface::ABSOLUTE_URL));
        return $this->kicadCache->get($cacheKey,
            function (ItemInterface $item) use ($category) {
                $item->tag(array_map($this->tagGenerator->getElementTypeCacheTag(...), self::PART_DEPENDENCIES));

                if ($this->category_depth >= 0) {
                    //Ensure that the category is set
                    if ($category === null) {
                        throw new NotFoundHttpException('Category must be set, if category_depth is greater than 1!');
                    }

                    $category_repo = $this->em->getRepository(Category::class);
                    if ($category->getLevel() >= $this->category_depth) {
                        //Get all parts for the category and its children
                        $parts = $category_repo->getPartsRecursive($category);
                    } else {
                        //Get only direct parts for the category (without children), as the category is not collapsed
                        $parts = $category_repo->getParts($category);
                    }
                } else {
                    //Get all parts
                    $parts = $this->em->getRepository(Part::class)->findAll();
                }

                $this->preloadPartCollections($parts);
                $parts = array_filter($parts, $this->shouldPartBeVisible(...));
                $names = $this->getUniqueNames($parts);

                $result = [];
                //Shared across all parts of this request, so the reference prefix of a category
                //(and its ancestors) only has to be resolved once, no matter how many parts use it.
                $categoryPrefixCache = [];
                $nextExpiration = null;
                foreach ($parts as $part) {
                    /*
                     * Despite the documentation, the KiCAD API can handle the full part details at this point already
                     * This prevents the need for a second request to get the part details, which would require hundreds
                     * of very slow requests. Returning it here massively improves the performance of the symbol choser,
                     * and KiCAD will reload individual part information, when its internal cache is expired, so it
                     * will also stay up to date with the latest information.
                     * This might increase the KiCAD API response size for a category, but overall perfomance boost is
                     * massive
                    */
                    $result[] = $this->getKiCADPart($part, $categoryPrefixCache, $names[$part->getID()]);

                    foreach ($part->getPartLots() as $lot) {
                        if ($lot->isExpired() === false && ($nextExpiration === null || $lot->getExpirationDate() < $nextExpiration)) {
                            $nextExpiration = $lot->getExpirationDate();
                        }
                    }
                }

                //The stock changes without any change of an entity, when a lot expires
                if ($nextExpiration !== null) {
                    $item->expiresAt($nextExpiration);
                }

                return $result;
            });
    }

    /**
     * getKiCADPart() reads several collections of every part. Initialize them for all given parts at once
     * (one query per collection and chunk), instead of lazy loading four collections per part.
     * The collections are loaded in separate queries, as joining all of them at once would multiply the rows.
     * The to-one associations read by getKiCADPart() are fetch-joined too (they do not multiply the rows),
     * so that every distinct footprint, manufacturer, supplier, etc. does not need its own query.
     * @param  Part[]  $parts
     */
    private function preloadPartCollections(array $parts): void
    {
        //Collection => to-one association of the collection elements that is also read
        $collections = [
            'attachments' => 'attachment_type',
            'orderdetails' => 'supplier',
            'partLots' => 'storage_location',
            'parameters' => null,
        ];

        foreach (array_chunk($parts, 1000) as $chunk) {
            $first = true;
            foreach ($collections as $collection => $nested) {
                $qb = $this->em->createQueryBuilder()
                    ->select('p', 'c')
                    ->from(Part::class, 'p')
                    ->leftJoin('p.'.$collection, 'c')
                    ->where('p IN (:parts)')
                    ->setParameter('parts', $chunk);
                if ($nested !== null) {
                    $qb->addSelect('n')->leftJoin('c.'.$nested, 'n');
                }
                //The to-one associations of the part itself only have to be loaded once
                if ($first) {
                    $qb->addSelect('f', 'm', 'u', 's')
                        ->leftJoin('p.footprint', 'f')
                        ->leftJoin('p.manufacturer', 'm')
                        ->leftJoin('p.partUnit', 'u')
                        ->leftJoin('p.partCustomState', 's');
                    $first = false;
                }
                $qb->getQuery()->getResult();
            }
        }
    }

    /**
     * KiCad identifies the parts of the library only by their name, so of multiple parts with the same name only one would
     * be usable. The oldest visible part keeps its name, and the ID is appended to the names of all others.
     * @param  Part[]  $parts
     * @return array<int, string> The names for KiCad, with the ID of the part as key
     */
    private function getUniqueNames(array $parts): array
    {
        $names = [];
        foreach ($parts as $part) {
            $names[$part->getID()] = $part->getName();
        }

        //Find all names which are used by multiple parts, independent of their category. Most names are unique, so
        //only the parts with duplicate names have to be loaded completely.
        $idsByName = [];
        foreach (array_chunk(array_unique($names), 1000) as $chunk) {
            $rows = $this->em->createQuery('SELECT p.id, p.name FROM '.Part::class.' p WHERE p.name IN (:names) ORDER BY p.id ASC')
                ->setParameter('names', $chunk)
                ->getArrayResult();
            foreach ($rows as $row) {
                $idsByName[$row['name']][] = $row['id'];
            }
        }
        $duplicateIds = array_merge([], ...array_values(array_filter($idsByName, static fn (array $ids): bool => count($ids) > 1)));

        //Parts which are not shown in KiCad do not need a name there
        $owners = [];
        foreach (array_chunk($duplicateIds, 1000) as $chunk) {
            $duplicates = $this->em->createQuery('SELECT p, c, f FROM '.Part::class.' p LEFT JOIN p.category c LEFT JOIN p.footprint f WHERE p.id IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getResult();
            foreach ($duplicates as $duplicate) {
                if ($this->shouldPartBeVisible($duplicate)) {
                    $name = $duplicate->getName();
                    $owners[$name] = min($owners[$name] ?? PHP_INT_MAX, $duplicate->getID());
                }
            }
        }

        $renamed = [];
        foreach ($names as $id => $name) {
            if (($owners[$name] ?? $id) !== $id) {
                $renamed[$id] = sprintf('%s (#%d)', $name, $id);
            }
        }

        //A generated name could also be the real name of another part, which would make two parts unusable again
        $taken = [];
        foreach (array_chunk(array_unique($renamed), 1000) as $chunk) {
            foreach ($this->em->createQuery('SELECT p.name FROM '.Part::class.' p WHERE p.name IN (:names)')
                         ->setParameter('names', $chunk)->getSingleColumnResult() as $name) {
                $taken[$name] = true;
            }
        }
        foreach ($renamed as $id => $name) {
            for ($i = 2; isset($taken[$name]); ++$i) {
                $name = sprintf('%s (#%d) %d', $names[$id], $id, $i);
            }
            $names[$id] = $name;
        }

        return $names;
    }

    /**
     * Returns the data of the given part in the format required by KiCad.
     * @param  string|null  $uniqueName  The name of the part in KiCad. If null, it is determined automatically.
     */
    public function getKiCADPart(Part $part, array &$categoryPrefixCache = [], ?string $uniqueName = null): array
    {
        //Parts which are not saved yet have no ID, which could be appended
        $uniqueName ??= $part->getID() === null ? $part->getName() : $this->getUniqueNames([$part])[$part->getID()];

        $result = [
            'id' => (string)$part->getId(),
            'name' => $uniqueName,
            "symbolIdStr" => $part->getEdaInfo()->getKicadSymbol() ?? $part->getCategory()?->getEdaInfo()->getKicadSymbol() ?? "",
            "exclude_from_bom" => $this->boolToKicadBool($part->getEdaInfo()->getExcludeFromBom() ?? $part->getCategory()?->getEdaInfo()->getExcludeFromBom() ?? false),
            "exclude_from_board" => $this->boolToKicadBool($part->getEdaInfo()->getExcludeFromBoard() ?? $part->getCategory()?->getEdaInfo()->getExcludeFromBoard() ?? false),
            "exclude_from_sim" => $this->boolToKicadBool($part->getEdaInfo()->getExcludeFromSim() ?? $part->getCategory()?->getEdaInfo()->getExcludeFromSim() ?? false),
            "description" => $part->getDescription(),
            "fields" => []
        ];

        $result["fields"]["footprint"] = $this->createField($part->getEdaInfo()->getKicadFootprint() ?? $part->getFootprint()?->getEdaInfo()->getKicadFootprint() ?? "");
        $result["fields"]["reference"] = $this->createField($this->getReferencePrefix($part, $categoryPrefixCache), true);
        $result["fields"]["value"] = $this->createField($part->getEdaInfo()->getValue() ?? $part->getName(), true);
        if ($this->kiCadEDASettings->exportTagsAsKeywords) {
            $result["fields"]["keywords"] = $this->createField($part->getTags());
        }

        //Use the part info page as Part-DB link. It must be an absolute URL.
        $partUrl = $this->urlGenerator->generate(
            'part_info',
            ['id' => $part->getId()],
            UrlGeneratorInterface::ABSOLUTE_URL
        );

        //Try to find an actual datasheet attachment (configurable: PDF URL vs Part-DB page link)
        if ($this->datasheetAsPdf) {
            $datasheetUrl = $this->findDatasheetUrl($part);
            $result["fields"]["datasheet"] = $this->createField($datasheetUrl ?? $partUrl);
        } else {
            $result["fields"]["datasheet"] = $this->createField($partUrl);
        }
        $result["fields"]["Part-DB URL"] = $this->createField($partUrl);

        //Add basic fields
        $result["fields"]["description"] = $this->createField($part->getDescription());
        if ($this->kiCadEDASettings->exportPartInfoFields && $part->getCategory() !== null) {
            $result["fields"]["Category"] = $this->createField($part->getCategory()->getFullPath('/'));
        }
        if ($part->getManufacturer() !== null) {
            $result["fields"]["Manufacturer"] = $this->createField($part->getManufacturer()->getName());
        }
        if ($part->getManufacturerProductNumber() !== "") {
            $result['fields']["MPN"] = $this->createField($part->getManufacturerProductNumber());
        }
        if ($this->kiCadEDASettings->exportPartInfoFields && $part->getManufacturingStatus() !== null) {
            $result["fields"]["Manufacturing Status"] = $this->createField(
            //Always use the english translation
                $this->translator->trans($part->getManufacturingStatus()->toTranslationKey(), locale: 'en')
            );
        }
        if ($this->kiCadEDASettings->exportPartInfoFields && $part->getFootprint() !== null) {
            $result["fields"]["Part-DB Footprint"] = $this->createField($part->getFootprint()->getName());
        }
        if ($this->kiCadEDASettings->exportPartInfoFields && $part->getPartUnit() !== null) {
            $unit = $part->getPartUnit()->getName();
            if ($part->getPartUnit()->getUnit() !== "") {
                $unit .= ' ('.$part->getPartUnit()->getUnit().')';
            }
            $result["fields"]["Part-DB Unit"] = $this->createField($unit);
        }
        if ($this->kiCadEDASettings->exportPartInfoFields && $part->getPartCustomState() !== null) {
            $customState = $part->getPartCustomState()->getName();
            $result["fields"]["Part-DB Custom state"] = $this->createField($customState);
        }
        if ($this->kiCadEDASettings->exportPartInfoFields && $part->isNeedsReview()) {
            $result["fields"]["Part-DB Needs Review"] = $this->createField('Yes');
        }
        if ($this->kiCadEDASettings->exportPartInfoFields && $part->getMass()) {
            $result["fields"]["Mass"] = $this->createField($part->getMass() . ' g');
        }
        $result["fields"]["Part-DB ID"] = $this->createField($part->getId());
        if ($this->kiCadEDASettings->exportPartInfoFields
            && $part->getIpn() !== null && $part->getIpn() !== '' && $part->getIpn() !== '0') {
            $result["fields"]["Part-DB IPN"] = $this->createField($part->getIpn());
        }

        //Add KiCost manufacturer fields (always present, independent of orderdetails)
        if ($this->kiCadEDASettings->exportKicostFields && $part->getManufacturer() !== null) {
            $result["fields"]["manf"] = $this->createField($part->getManufacturer()->getName());
        }
        if ($this->kiCadEDASettings->exportKicostFields && $part->getManufacturerProductNumber() !== "") {
            $result['fields']['manf#'] = $this->createField($part->getManufacturerProductNumber());
        }

        // Add supplier information from orderdetails (include obsolete orderdetails)
        // If any orderdetail has eda_visibility explicitly set to true, only export those;
        // otherwise export all (backward compat when no flags are set)
        $allOrderdetails = $part->getOrderdetails(false);
        if (($this->kiCadEDASettings->exportSupplierFields || $this->kiCadEDASettings->exportKicostFields)
            && $allOrderdetails->count() > 0) {
            $hasExplicitEdaVisibility = false;
            foreach ($allOrderdetails as $od) {
                if ($od->isEdaVisibility() !== null) {
                    $hasExplicitEdaVisibility = true;
                    break;
                }
            }

            $supplierCounts = [];
            $kicostFieldsFromObsolete = [];
            foreach ($allOrderdetails as $orderdetail) {
                if ($orderdetail->getSupplier() !== null && $orderdetail->getSupplierPartNr() !== '') {
                    // When explicit flags exist, filter by resolved visibility
                    $resolvedVisibility = $orderdetail->isEdaVisibility() ?? $this->kiCadEDASettings->defaultOrderdetailsVisibility;
                    if ($hasExplicitEdaVisibility && !$resolvedVisibility) {
                        continue;
                    }

                    $supplierName = $orderdetail->getSupplier()->getName() . ' SPN';

                    if (!isset($supplierCounts[$supplierName])) {
                        $supplierCounts[$supplierName] = 0;
                    }
                    $supplierCounts[$supplierName]++;

                    // Create field name with sequential number if more than one from same supplier
                    $fieldName = $supplierCounts[$supplierName] > 1
                        ? $supplierName . ' ' . $supplierCounts[$supplierName]
                        : $supplierName;

                    if ($this->kiCadEDASettings->exportSupplierFields) {
                        $result["fields"][$fieldName] = $this->createField($orderdetail->getSupplierPartNr());
                    }

                    //Also add a KiCost-compatible field (supplier_name# = SPN). There can be only one per supplier, so use the
                    //first one, which is not obsolete (if possible)
                    if ($this->kiCadEDASettings->exportKicostFields) {
                        $kicostFieldName = mb_strtolower($orderdetail->getSupplier()->getName()) . '#';
                        $obsolete = $orderdetail->getObsolete();
                        if (!isset($kicostFieldsFromObsolete[$kicostFieldName])
                            || ($kicostFieldsFromObsolete[$kicostFieldName] && !$obsolete)) {
                            $kicostFieldsFromObsolete[$kicostFieldName] = $obsolete;
                            $result["fields"][$kicostFieldName] = $this->createField($orderdetail->getSupplierPartNr());
                        }
                    }
                }
            }
        }

        //Add stock quantity and storage locations (only count non-expired lots with known quantity)
        if ($this->kiCadEDASettings->exportStockFields) {
            $totalStock = 0;
            $locations = [];
            foreach ($part->getPartLots() as $lot) {
                $isAvailable = !$lot->isInstockUnknown() && $lot->isExpired() !== true;
                if ($isAvailable) {
                    $totalStock += $lot->getAmount();
                    if ($lot->getAmount() > 0 && $lot->getStorageLocation() !== null) {
                        $locations[] = $lot->getStorageLocation()->getName();
                    }
                }
            }
            $result['fields']['Stock'] = $this->createField($totalStock);
            if ($locations !== []) {
                $result['fields']['Storage Location'] = $this->createField(implode(', ', array_unique($locations)));
            }
        }

        //Add parameters marked for EDA export (explicit true, or system default when null)
        foreach ($part->getParameters() as $parameter) {
            $paramVisibility = $parameter->isEdaVisibility() ?? $this->kiCadEDASettings->defaultParameterVisibility;
            if ($paramVisibility && $parameter->getName() !== '') {
                $fieldName = $parameter->getName();
                //Don't overwrite hardcoded fields
                $kicadName = mb_strtolower($fieldName);
                $isKicadField = in_array($kicadName, self::KICAD_FIELDS, true) && isset($result['fields'][$kicadName]);
                if (!$isKicadField && !isset($result['fields'][$fieldName])) {
                    //Whether the field should be visible in the schematic symbol (explicit, or system default when null)
                    $symbolVisibility = $parameter->isEdaSymbolVisibility() ?? $this->kiCadEDASettings->defaultParameterSymbolVisibility;
                    $result['fields'][$fieldName] = $this->createField($parameter->getFormattedValue(), $symbolVisibility);
                }
            }
        }

        return $result;
    }

    /**
     * Fingerprint of every setting that changes the content of a serialized part.
     */
    private function edaSettingsFingerprint(): string
    {
        return hash("xxh3", json_encode([
            $this->datasheetAsPdf,
            $this->kiCadEDASettings->defaultOrderdetailsVisibility,
            $this->kiCadEDASettings->defaultParameterVisibility,
            $this->kiCadEDASettings->defaultParameterSymbolVisibility,
            $this->kiCadEDASettings->exportStockFields,
            $this->kiCadEDASettings->exportSupplierFields,
            $this->kiCadEDASettings->exportKicostFields,
            $this->kiCadEDASettings->exportPartInfoFields,
            $this->kiCadEDASettings->exportTagsAsKeywords,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Resolve the reference prefix for the given part.
     *
     * A part without its own reference prefix inherits the prefix of the closest category
     * ancestor that defines one (a category tree can be several levels deep, see issue #1535).
     * If neither the part nor any category ancestor defines a prefix, 'U' is used as fallback.
     *
     * @param  Part  $part The part for which to resolve the reference prefix.
     * @param  array  $cache Reference prefix cache (keyed by category ID) to avoid repeated
     *                       ancestor lookups for the same category across parts of a request.
     */
    private function getReferencePrefix(Part $part, array &$cache = []): string
    {
        $prefix = $part->getEdaInfo()->getReferencePrefix();
        if ($prefix !== null && $prefix !== '') {
            return $prefix;
        }

        $category = $part->getCategory();
        if ($category === null) {
            return 'U';
        }

        return $this->resolveCategoryReferencePrefix($category, $cache);
    }

    /**
     * Resolves the effective reference prefix of a category: the prefix of the closest ancestor
     * (including the category itself) that defines one, or 'U' as fallback.
     *
     * Every category visited while walking up the tree is memoized in $cache, so subsequent calls
     * for the same category, or for any of its descendants seen earlier in the same request, are
     * resolved in O(1) instead of re-walking the ancestor chain.
     *
     * @param  array  $cache Reference prefix cache (keyed by category ID), shared across calls.
     */
    private function resolveCategoryReferencePrefix(Category $category, array &$cache): string
    {
        $visited = [];
        $current = $category;
        $depth = 0;
        $result = 'U';

        while ($current !== null && $depth < 20) {
            $id = $current->getId();
            if ($id !== null && isset($cache[$id])) {
                $result = $cache[$id];
                break;
            }

            $visited[] = $current;

            $prefix = $current->getEdaInfo()->getReferencePrefix();
            if ($prefix !== null && $prefix !== '') {
                $result = $prefix;
                break;
            }

            $current = $current->getParent();
            ++$depth;
        }

        //Cache the resolved prefix for every category on the walked path, not just the starting one.
        foreach ($visited as $visitedCategory) {
            $id = $visitedCategory->getId();
            if ($id !== null) {
                $cache[$id] = $result;
            }
        }

        return $result;
    }

    /**
     * Determine if the given part should be visible for the EDA.
     * @param  Category  $category
     * @return bool
     */
    private function shouldCategoryBeVisible(Category $category): bool
    {
        $eda_info = $category->getEdaInfo();

        //If the category visibility is explicitly set, then use it
        if ($eda_info->getVisibility() !== null) {
            return $eda_info->getVisibility();
        }

        //try to check if the fields were set
        if ($eda_info->getKicadSymbol() !== null
            || $eda_info->getReferencePrefix() !== null) {
            return true;
        }

        //Check if there is any part in this category, which should be visible
        $category_repo = $this->em->getRepository(Category::class);
        if ($category->getLevel() >= $this->category_depth) {
            //Get all parts for the category and its children
            $parts = $category_repo->getPartsRecursive($category);
        } else {
            //Get only direct parts for the category (without children), as the category is not collapsed
            $parts = $category_repo->getParts($category);
        }

        foreach ($parts as $part) {
            if ($this->shouldPartBeVisible($part)) {
                return true;
            }
        }

        //Otherwise the category should be not visible
        return false;
    }

    /**
     * Determine if the given part should be visible for the EDA.
     * @param  Part  $part
     * @return bool
     */
    private function shouldPartBeVisible(Part $part): bool
    {
        $eda_info = $part->getEdaInfo();
        $category = $part->getCategory();

        //If the user set a visibility, then use it
        if ($eda_info->getVisibility() !== null) {
            return $eda_info->getVisibility();
        }

        //If the part has a category, then use the category visibility if possible
        if ($category && $category->getEdaInfo()->getVisibility() !== null) {
            return $category->getEdaInfo()->getVisibility();
        }

        //If both are null, then we try to determine the visibility based on if fields are set
        if ($eda_info->getKicadSymbol() !== null
            || $eda_info->getKicadFootprint() !== null
            || $eda_info->getReferencePrefix() !== null
            || $eda_info->getValue() !== null) {
            return true;
        }

        //Check also if the fields are set for the category (if it exists)
        if ($category && (
                $category->getEdaInfo()->getKicadSymbol() !== null
                || $category->getEdaInfo()->getReferencePrefix() !== null
            )) {
            return true;
        }
        //And on the footprint
        //Otherwise the part should be not visible
        return $part->getFootprint() && $part->getFootprint()->getEdaInfo()->getKicadFootprint() !== null;
    }

    /**
     * Converts a boolean value to the format required by KiCAD.
     * @param  bool  $value
     * @return string
     */
    private function boolToKicadBool(bool $value): string
    {
        return $value ? 'True' : 'False';
    }

    /**
     * Creates a field array for KiCAD
     * @param  string|int|float  $value
     * @param  bool  $visible
     * @return array
     */
    private function createField(string|int|float $value, bool $visible = false): array
    {
        return [
            'value' => (string)$value,
            'visible' => $this->boolToKicadBool($visible),
        ];
    }

    /**
     * Finds the URL to the actual datasheet file for the given part.
     * Searches attachments by type name, attachment name, and file extension.
     * @return string|null The datasheet URL, or null if no datasheet was found.
     */
    private function findDatasheetUrl(Part $part): ?string
    {
        $firstPdf = null;

        foreach ($part->getAttachments() as $attachment) {
            //Check if the name of the attachment or its type contains "datasheet"
            $names = mb_strtolower(($attachment->getAttachmentType()?->getName() ?? ''))."\n".mb_strtolower($attachment->getName());
            if (array_any(self::DATASHEET_NAMES, static fn (string $name): bool => str_contains($names, $name))) {
                return $this->getAttachmentUrl($attachment);
            }

            //Track first PDF as fallback (check internal extension or external URL path)
            if ($firstPdf === null) {
                $extension = $attachment->getExtension();
                if ($extension === null && $attachment->hasExternal()) {
                    $urlPath = parse_url($attachment->getExternalPath(), PHP_URL_PATH);
                    $extension = is_string($urlPath) ? strtolower(pathinfo($urlPath, PATHINFO_EXTENSION)) : null;
                }
                if ($extension === 'pdf') {
                    $firstPdf = $attachment;
                }
            }
        }

        //Use first PDF attachment as fallback
        if ($firstPdf !== null) {
            return $this->getAttachmentUrl($firstPdf);
        }

        return null;
    }

    /**
     * Returns an absolute URL for viewing the given attachment.
     * Prefers the external URL (direct link) over the internal view route.
     */
    private function getAttachmentUrl(Attachment $attachment): string
    {
        if ($attachment->hasExternal()) {
            return $attachment->getExternalPath();
        }

        return $this->urlGenerator->generate(
            'attachment_view',
            ['id' => $attachment->getId()],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }
}
