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


namespace App\Services\InfoProviderSystem;

use App\Entity\Attachments\Attachment;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Base\AbstractStructuralDBElement;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\InfoProviderReference;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\ManufacturingStatus;
use App\Entity\Parts\Part;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Currency;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Services\InfoProviderSystem\DTOs\FileDTO;
use App\Services\InfoProviderSystem\DTOs\ParameterDTO;
use App\Services\InfoProviderSystem\DTOs\PartDetailDTO;
use App\Services\InfoProviderSystem\DTOs\PriceDTO;
use App\Services\InfoProviderSystem\DTOs\PurchaseInfoDTO;
use App\Settings\SystemSettings\LocalizationSettings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * This class converts DTOs to entities which can be persisted in the DB
 * @see \App\Tests\Services\InfoProviderSystem\DTOtoEntityConverterTest
 */
final class DTOtoEntityConverter
{
    private const TYPE_DATASHEETS_NAME = 'Datasheet';
    private const TYPE_IMAGE_NAME = 'Image';

    private readonly string $base_currency;

    public function __construct(private readonly EntityManagerInterface $em, LocalizationSettings $localizationSettings)
    {
        $this->base_currency = $localizationSettings->baseCurrency;
    }

    /**
     * Converts the given DTO to a PartParameter entity.
     * @param  ParameterDTO  $dto
     * @param  PartParameter  $entity The entity to apply the DTO on. If null a new entity will be created
     * @return PartParameter
     */
    public function convertParameter(ParameterDTO $dto, PartParameter $entity = new PartParameter()): PartParameter
    {
        $entity->setName($dto->name);
        $entity->setValueText($dto->value_text ?? '');
        $entity->setValueTypical($dto->value_typ);
        $entity->setValueMin($dto->value_min);
        $entity->setValueMax($dto->value_max);
        $entity->setUnit($dto->unit ?? '');
        $entity->setSymbol($dto->symbol ?? '');
        $entity->setGroup($dto->group ?? '');

        return $entity;
    }

    /**
     * Converts the given DTO to a Pricedetail entity.
     * @param  PriceDTO  $dto
     * @param  Pricedetail  $entity
     * @return Pricedetail
     */
    public function convertPrice(PriceDTO $dto, Pricedetail $entity = new Pricedetail()): Pricedetail
    {
        $entity->setMinDiscountQuantity($dto->minimum_discount_amount);
        $entity->setPrice($dto->getPriceAsBigDecimal());
        $entity->setPriceRelatedQuantity($dto->price_related_quantity);

        if ($dto->currency_iso_code !== null) {
            $entity->setCurrency($this->getCurrency($dto->currency_iso_code));
        } else {
            $entity->setCurrency(null);
        }

        return $entity;
    }

    /**
     * Converts the given DTO to an orderdetail entity.
     */
    public function convertPurchaseInfo(PurchaseInfoDTO $dto, Orderdetail $entity = new Orderdetail()): Orderdetail
    {
        $entity->setSupplierpartnr($dto->order_number);
        $entity->setSupplierProductUrl($dto->product_url ?? '');

        $entity->setSupplier($this->getOrCreateEntityNonNull(Supplier::class, $dto->distributor_name));
        //An orderdetail can only have one price per quantity, so keep the first one (e.g. if multiple currencies are given)
        $quantities = [];
        foreach ($dto->prices as $price) {
            if (in_array($price->minimum_discount_amount, $quantities, true)) {
                continue;
            }
            $quantities[] = $price->minimum_discount_amount;
            $entity->addPricedetail($this->convertPrice($price));
        }

        $entity->setPricesIncludesVAT($dto->prices_include_vat);
        //The stock is stamped with the current time. The DTO can come from the info provider cache, so the value can
        //be up to a few days older than that - which is precise enough to tell a fresh stock from a stale one.
        $entity->setAvailableAmount($dto->available_amount);

        return $entity;
    }

    /**
     * Converts the given DTO to an Attachment entity.
     * @param  FileDTO  $dto
     * @param  AttachmentType  $type The type which should be used for the attachment
     * @param  PartAttachment  $entity
     * @return PartAttachment
     */
    public function convertFile(FileDTO $dto, AttachmentType $type, PartAttachment $entity = new PartAttachment()): PartAttachment
    {
        $entity->setURL($dto->url);

        $entity->setAttachmentType($type);

        //If no name is given, try to extract the name from the URL
        if ($dto->name === null || $dto->name === '' || $dto->name === '0') {
            $entity->setName($this->getAttachmentNameFromURL($dto->url));
        } else {
            $entity->setName($dto->name);
        }

        return $entity;
    }

    private function getAttachmentNameFromURL(string $url): string
    {
        return basename(parse_url($url, PHP_URL_PATH));
    }

    /**
     * Converts a PartDetailDTO to a Part entity
     * @param  PartDetailDTO  $dto
     * @param  Part  $entity The part entity to fill
     * @return Part
     */
    public function convertPart(PartDetailDTO $dto, Part $entity = new Part()): Part
    {
        $entity->setName($dto->name);
        $entity->setDescription($dto->description ?? '');
        $entity->setComment($dto->notes ?? '');

        $entity->setMass($dto->mass);

        //Try to map the category to an existing entity (but never create a new one)
        if ($dto->category) {
            //@phpstan-ignore-next-line For some reason php does not recognize the repo returns a category
            $entity->setCategory($this->em->getRepository(Category::class)->findForInfoProvider($dto->category));
        }

        $entity->setManufacturer($this->getOrCreateEntity(Manufacturer::class, $dto->manufacturer));
        $entity->setFootprint($this->getOrCreateEntity(Footprint::class, $dto->footprint));

        $entity->setManufacturerProductNumber($dto->mpn ?? '');
        $entity->setManufacturingStatus($dto->manufacturing_status ?? ManufacturingStatus::NOT_SET);
        $entity->setManufacturerProductURL($dto->manufacturer_product_url ?? '');

        $entity->setGtin($dto->gtin);

        //Set the provider reference on the part
        $entity->setProviderReference(InfoProviderReference::fromPartDTO($dto));

        $param_groups = [];

        //Add parameters
        foreach ($dto->parameters ?? [] as $parameter) {
            $new_param = $this->convertParameter($parameter);

            $key = $new_param->getName() . '##' . $new_param->getGroup();
            //If there is already an parameter with the same name and group, rename the new parameter, by suffixing a number
            if (count($param_groups[$key] ?? []) > 0) {
                $new_param->setName($new_param->getName() . ' (' . (count($param_groups[$key]) + 1) . ')');
            }

            $param_groups[$key][] = $new_param;

            $entity->addParameter($new_param);
        }

        //Add preview image
        $image_type = $this->getImageType();

        //Ignore URLs with unsafe schemes (like javascript:), which could be used for XSS
        if ($dto->preview_image_url && Attachment::isSafeExternalURL($dto->preview_image_url)) {
            $preview_image = new PartAttachment();
            $preview_image->setURL($dto->preview_image_url);
            $preview_image->setName('Main image');
            $preview_image->setAttachmentType($image_type);

            $entity->addAttachment($preview_image);
            $entity->setMasterPictureAttachment($preview_image);
        }

        $attachments_grouped = [];

        //Add other images
        $images = $this->files_unique($dto->images ?? []);
        foreach ($images as $image) {
            //Ensure that the image is not the same as the preview image
            if ($image->url === $dto->preview_image_url || !Attachment::isSafeExternalURL($image->url)) {
                continue;
            }

            $attachment = $this->convertFile($image, $image_type);

            $attachments_grouped[$attachment->getName()][] = $attachment;
            if (count($attachments_grouped[$attachment->getName()]) > 1) {
                $attachment->setName($attachment->getName() . ' (' . (count($attachments_grouped[$attachment->getName()]) + 1) . ')');
            }


            $entity->addAttachment($attachment);
        }

        //Add datasheets
        $datasheet_type = $this->getDatasheetType();
        $datasheets = $this->files_unique($dto->datasheets ?? []);
        foreach ($datasheets as $datasheet) {
            if (!Attachment::isSafeExternalURL($datasheet->url)) {
                continue;
            }

            $attachment = $this->convertFile($datasheet, $datasheet_type);

            $attachments_grouped[$attachment->getName()][] = $attachment;
            if (count($attachments_grouped[$attachment->getName()]) > 1) {
                $attachment->setName($attachment->getName() . ' (' . (count($attachments_grouped[$attachment->getName()])) . ')');
            }

            $entity->addAttachment($attachment);
        }

        //Add orderdetails and prices
        //A provider can list several offers of a distributor under the same order number (e.g. from different
        //warehouses or lots). A part can only have one orderdetail per supplier and order number (see the
        //UniqueEntity constraint on Orderdetail), so these offers are merged into one orderdetail.
        $orderdetails = [];
        foreach ($dto->vendor_infos ?? [] as $vendor_info) {
            $orderdetail = $this->convertPurchaseInfo($vendor_info);
            //Suppliers of the same name are the same object here, even if they are new (see findOrCreateForInfoProvider())
            $key = spl_object_id($orderdetail->getSupplier()) . "\0" . $orderdetail->getSupplierPartNr();

            if (isset($orderdetails[$key])) {
                $this->mergeOffer($orderdetails[$key], $orderdetail);
                continue;
            }

            $orderdetails[$key] = $orderdetail;
            $entity->addOrderdetail($orderdetail);
        }

        return $entity;
    }

    /**
     * Merges a further offer of the same supplier and order number into the orderdetail of the first one.
     * The first offer wins for everything it has: price tiers are only added for quantities it has no price for,
     * and its product URL is only replaced if it has none. Of the stocks, the highest one is taken, as the offers
     * can also describe the same stock (e.g. for different regions), which must not be counted twice.
     */
    private function mergeOffer(Orderdetail $target, Orderdetail $other): void
    {
        $prices_added = false;
        foreach ($other->getPricedetails() as $other_price) {
            foreach ($target->getPricedetails() as $target_price) {
                if ($target_price->getMinDiscountQuantity() === $other_price->getMinDiscountQuantity()) {
                    continue 2;
                }
            }
            $target->addPricedetail($other_price);
            $prices_added = true;
        }

        //Orderdetail::findPriceForQty() expects the price tiers to be sorted by quantity. The database sorts them only
        //on loading, so the merged tiers must be sorted here, for anything that uses the part before it is saved.
        if ($prices_added) {
            $prices = $target->getPricedetails()->toArray();
            usort($prices, static fn(Pricedetail $a, Pricedetail $b): int
                => $a->getMinDiscountQuantity() <=> $b->getMinDiscountQuantity());
            $target->getPricedetails()->clear();
            foreach ($prices as $price) {
                $target->addPricedetail($price);
            }
        }

        if ($target->getSupplierProductUrl(true) === '' && $other->getSupplierProductUrl(true) !== '') {
            $target->setSupplierProductUrl($other->getSupplierProductUrl(true));
        }

        if ($other->getAvailableAmount() !== null
            && ($target->getAvailableAmount() === null || $other->getAvailableAmount() > $target->getAvailableAmount())) {
            $target->setAvailableAmount($other->getAvailableAmount(), $other->getAvailableAmountUpdatedAt());
        }
    }

    /**
     * Returns the given array of files with all duplicates removed.
     * @param  FileDTO[]  $files
     * @return FileDTO[]
     */
    private function files_unique(array $files): array
    {
        $unique = [];
        //We use the URL and name as unique identifier. If two file DTO have the same URL and name, they are considered equal
        //and get filtered out, if it already exists in the array
        foreach ($files as $file) {
            //Skip already existing files, to preserve the order. The second condition ensure that we keep the version with a name over the one without a name
            if (isset($unique[$file->url]) && $unique[$file->url]->name !== null) {
                continue;
            }
            $unique[$file->url] = $file;
        }

        return array_values($unique);
    }

    /**
     * Get the existing entity of the given class with the given name or create it if it does not exist.
     * If the name is null, null is returned.
     * @template T of AbstractStructuralDBElement
     * @param  string  $class
     * @phpstan-param class-string<T> $class
     * @param  string|null  $name
     * @return AbstractStructuralDBElement|null
     * @phpstan-return T|null
     */
    private function getOrCreateEntity(string $class, ?string $name): ?AbstractStructuralDBElement
    {
        //Fall through to make converting easier
        if ($name === null) {
            return null;
        }

        return $this->getOrCreateEntityNonNull($class, $name);
    }

    /**
     * Get the existing entity of the given class with the given name or create it if it does not exist.
     * @template T of AbstractStructuralDBElement
     * @param  string  $class The class of the entity to create
     * @phpstan-param class-string<T> $class
     * @param  string  $name The name of the entity to create
     * @return AbstractStructuralDBElement
     * @phpstan-return T
     */
    private function getOrCreateEntityNonNull(string $class, string $name): AbstractStructuralDBElement
    {
        return $this->em->getRepository($class)->findOrCreateForInfoProvider($name);
    }

    /**
     * Returns the currency entity for the given ISO code or create it if it does not exist
     * @param  string  $iso_code
     * @return Currency|null
     */
    private function getCurrency(string $iso_code): ?Currency
    {
        //Check if the currency is the base currency (then we can just return null)
        if ($iso_code === $this->base_currency) {
            return null;
        }

        return $this->em->getRepository(Currency::class)->findOrCreateByISOCode($iso_code);
    }

    /**
     * Returns the attachment type used for datasheets or creates it if it does not exist
     * @return AttachmentType
     */
    public function getDatasheetType(): AttachmentType
    {
        /** @var AttachmentType $tmp */
        $tmp = $this->em->getRepository(AttachmentType::class)->findOrCreateForInfoProvider(self::TYPE_DATASHEETS_NAME);

        //If the entity was newly created, set the file filter
        if ($tmp->getID() === null) {
            $tmp->setFiletypeFilter('application/pdf');
            $tmp->setAlternativeNames([self::TYPE_DATASHEETS_NAME]);
        }

        return $tmp;
    }

    /**
     * Returns the attachment type used for datasheets or creates it if it does not exist
     * @return AttachmentType
     */
    private function getImageType(): AttachmentType
    {
        /** @var AttachmentType $tmp */
        $tmp = $this->em->getRepository(AttachmentType::class)->findOrCreateForInfoProvider(self::TYPE_IMAGE_NAME);

        //If the entity was newly created, set the file filter
        if ($tmp->getID() === null) {
            $tmp->setFiletypeFilter('image/*');
            $tmp->setAlternativeNames([self::TYPE_IMAGE_NAME]);
        }

        return $tmp;
    }

}
