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

namespace App\Entity\Attachments;

use ApiPlatform\Doctrine\Common\Filter\DateFilterInterface;
use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\MultiSortFilter;
use App\Entity\Base\AbstractDBElement;
use App\State\StructuralElementRemoveProcessor;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\McpToolCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\Serializer\Filter\PropertyFilter;
use App\ApiPlatform\Filter\LikeFilter;
use App\Entity\AlternativeNames\AttachmentTypeAlternativeName;
use App\Repository\StructuralDBElementRepository;
use Doctrine\DBAL\Types\Types;
use App\Entity\Base\AbstractStructuralDBElement;
use App\Entity\Attribute\AdminCrud;
use App\Entity\Attribute\EntityConfig;
use App\Entity\Attachments\AttachmentTypeAttachment;
use App\Entity\Parameters\AttachmentTypeParameter;
use App\Form\AdminPages\AttachmentTypeAdminForm;
use App\Mcp\DTO\StructuralElementOverview;
use App\Mcp\DTO\StructuralElementSearchInput;
use App\Services\AdminPages\Extension\AttachmentTypeAdminExtension;
use App\State\Mcp\ListStructuralElementsProcessor;
use App\Validator\Constraints\ValidFileFilter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use SortDirection;
use Symfony\Component\Serializer\Attribute\DiscriminatorMapType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Class AttachmentType.
 * @see \App\Tests\Entity\Attachments\AttachmentTypeTest
 * @extends AbstractStructuralDBElement<AttachmentTypeAttachment, AttachmentTypeParameter, AttachmentTypeAlternativeName>
 */
#[EntityConfig(routeBase: 'attachment_type', icon: 'fa-file-alt')]
#[AdminCrud(formClass: AttachmentTypeAdminForm::class, extensionClass: AttachmentTypeAdminExtension::class)]
#[ORM\Entity(repositoryClass: StructuralDBElementRepository::class)]
#[ORM\Table(name: '`attachment_types`')]
#[ORM\Index(name: 'attachment_types_idx_name', columns: ['name'])]
#[ORM\Index(name: 'attachment_types_idx_parent_name', columns: ['parent_id', 'name'])]
#[ApiResource(
    operations: [
        new Get(security: 'is_granted("read", object)'),
        new GetCollection(security: 'is_granted("@attachment_types.read")'),
        new Post(securityPostDenormalize: 'is_granted("create", object)'),
        new Patch(security: 'is_granted("edit", object)'),
        new Delete(security: 'is_granted("delete", object)', processor: StructuralElementRemoveProcessor::class),
        new GetCollection(
            uriTemplate: '/attachment_types/{id}/children.{_format}',
            uriVariables: ['id' => new Link(fromProperty: 'children', fromClass: AttachmentType::class)],
            openapi: new Operation(summary: 'Retrieves the children elements of an attachment type.'),
            security: 'is_granted("@attachment_types.read")'
        ),
    ],
    normalizationContext: ['groups' => ['attachment_type:read', 'api:basic:read'], 'openapi_definition_name' => 'Read'],
    denormalizationContext: ['groups' => ['attachment_type:write', 'api:basic:write', 'attachment:write', 'parameter:write'], 'openapi_definition_name' => 'Write'],
    mcp: [
        'list_attachment_types' => new McpToolCollection(
            title: 'List/search attachment types',
            description: 'List all attachment types (e.g. "Image", "Datasheet"), optionally filtered by a keyword matched against the name and comment. Every attachment must have a type; use the ID returned here as attachmentTypeId for add_part_attachment. Each entry includes its full hierarchical path, and results are sorted by that path so parents are immediately followed by their own children.',
            annotations: ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            normalizationContext: ['groups' => ['mcp_structural_overview:read']],
            security: 'is_granted("@attachment_types.read")',
            input: StructuralElementSearchInput::class,
            output: StructuralElementOverview::class,
            processor: ListStructuralElementsProcessor::class,
        ),
    ],
)]
#[QueryParameter(key: 'properties', filter: new PropertyFilter())]
#[QueryParameter(key: ':property', filter: new LikeFilter(), properties: ['name', 'comment'])]
#[QueryParameter(key: ':property', filter: new DateFilter(), properties: ['addedDate', 'lastModified'], filterContext: DateFilterInterface::EXCLUDE_NULL)]
#[QueryParameter(key: 'order', filter: new MultiSortFilter(), properties: ['name', 'id', 'addedDate', 'lastModified'])]
#[DiscriminatorMapType('attachment_type', class: AbstractDBElement::class)]
class AttachmentType extends AbstractStructuralDBElement
{
    #[ORM\OneToMany(targetEntity: AttachmentType::class, mappedBy: 'parent', cascade: ['persist'])]
    #[ORM\OrderBy(['name' => SortDirection::Ascending])]
    protected Collection $children;

    #[ORM\ManyToOne(targetEntity: AttachmentType::class, inversedBy: 'children')]
    #[ORM\JoinColumn(name: 'parent_id')]
    #[Groups(['attachment_type:read', 'attachment_type:write'])]
    #[ApiProperty(readableLink: true, writableLink: false)]
    protected ?AbstractStructuralDBElement $parent = null;

    /**
     * @var string A comma separated list of file types, which are allowed for attachment files.
     * Must be in the format of <pre><input type=file></pre> accept attribute
     * (See https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input/file#Unique_file_type_specifiers).
     */
    #[ORM\Column(type: Types::TEXT)]
    #[ValidFileFilter]
    #[Groups(['attachment_type:read', 'attachment_type:write', 'import', 'extended'])]
    protected string $filetype_filter = '';

    /**
     * @var Collection<int, AttachmentTypeAttachment>
     */
    #[Assert\Valid]
    #[ORM\OneToMany(targetEntity: AttachmentTypeAttachment::class, mappedBy: 'element', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['name' => SortDirection::Ascending])]
    #[Groups(['attachment_type:read', 'attachment_type:write', 'import', 'full'])]
    protected Collection $attachments;

    #[ORM\ManyToOne(targetEntity: AttachmentTypeAttachment::class)]
    #[ORM\JoinColumn(name: 'id_preview_attachment', onDelete: 'SET NULL')]
    #[Groups(['attachment_type:read', 'attachment_type:write', 'full'])]
    protected ?Attachment $master_picture_attachment = null;

    /** @var Collection<int, AttachmentTypeParameter>
     */
    #[Assert\Valid]
    #[ORM\OneToMany(targetEntity: AttachmentTypeParameter::class, mappedBy: 'element', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['group' => SortDirection::Ascending, 'name' => SortDirection::Ascending])]
    #[Groups(['attachment_type:read', 'attachment_type:write', 'import', 'full'])]
    protected Collection $parameters;

    #[ORM\OneToMany(targetEntity: AttachmentTypeAlternativeName::class, mappedBy: 'element', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['sort_index' => SortDirection::Ascending, 'name' => SortDirection::Ascending])]
    protected Collection $alternative_names;

    /**
     * @var Collection<Attachment>
     */
    #[ORM\OneToMany(targetEntity: Attachment::class, mappedBy: 'attachment_type')]
    protected Collection $attachments_with_type;

    /**
     * @var string[]|null A list of allowed targets where this attachment type can be assigned to, as a list of portable names
     */
    #[ORM\Column(type: Types::SIMPLE_ARRAY, nullable: true)]
    protected ?array $allowed_targets = null;

    /**
     * @var class-string<Attachment>[]|null
     */
    protected ?array $allowed_targets_parsed_cache = null;

    #[Groups(['attachment_type:read'])]
    protected ?\DateTimeImmutable $addedDate = null;
    #[Groups(['attachment_type:read'])]
    protected ?\DateTimeImmutable $lastModified = null;


    public function __construct()
    {
        $this->children = new ArrayCollection();
        $this->parameters = new ArrayCollection();
        $this->alternative_names = new ArrayCollection();
        parent::__construct();
        $this->attachments = new ArrayCollection();
        $this->attachments_with_type = new ArrayCollection();
    }

    /**
     * Get all attachments ("Attachment" objects) with this type.
     *
     * @return Collection all attachments with this type, as a one-dimensional array of Attachments
     *                                 (sorted by their names)
     * @phpstan-return Collection<int, Attachment>
     */
    public function getAttachmentsForType(): Collection
    {
        return $this->attachments_with_type;
    }

    /**
     * Gets a filter, which file types are allowed for attachment files.
     * Must be in the format of <input type=file> accept attribute
     * (See https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input/file#Unique_file_type_specifiers).
     */
    public function getFiletypeFilter(): string
    {
        return $this->filetype_filter;
    }

    /**
     * Sets the filetype filter pattern.
     *
     * @param string $filetype_filter The new filetype filter
     *
     * @return $this
     */
    public function setFiletypeFilter(string $filetype_filter): self
    {
        $this->filetype_filter = $filetype_filter;

        return $this;
    }

    /**
     * Checks if this attachment type allows pictures (i.e. if the filetype filter allows image files).
     * If no filetype filter is set, this method returns true, as it is assumed that all file types are allowed.
     * @return bool
     */
    public function allowsPictures(): bool
    {
        if ($this->filetype_filter === '') {
            return true;
        }

        foreach (explode(',', $this->filetype_filter) as $allowed) {
            $allowed = strtolower(trim($allowed));

            if ($allowed === '*' || $allowed === '*/*' || str_starts_with($allowed, 'image/')) {
                return true;
            }

            if (in_array(ltrim($allowed, '.'), Attachment::PICTURE_EXTS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns a list of allowed targets as class names (e.g. PartAttachment::class), where this attachment type can be assigned to. If null, there are no restrictions.
     * @return class-string<Attachment>[]|null
     */
    public function getAllowedTargets(): ?array
    {
        //Use cached value if available
        if ($this->allowed_targets_parsed_cache !== null) {
            return $this->allowed_targets_parsed_cache;
        }

        if (empty($this->allowed_targets)) {
            return null;
        }

        $tmp = [];
        foreach ($this->allowed_targets as $target) {
            if (isset(Attachment::ORM_DISCRIMINATOR_MAP[$target])) {
                $tmp[] = Attachment::ORM_DISCRIMINATOR_MAP[$target];
            }
            //Otherwise ignore the entry, as it is invalid
        }

        //Cache the parsed value
        $this->allowed_targets_parsed_cache = $tmp;
        return $tmp;
    }

    /**
     * Sets the allowed targets for this attachment type. Allowed targets are specified as a list of class names (e.g. PartAttachment::class). If null is passed, there are no restrictions.
     * @param  class-string<Attachment>[]|null  $allowed_targets
     * @return $this
     */
    public function setAllowedTargets(?array $allowed_targets): self
    {
        if ($allowed_targets === null) {
            $this->allowed_targets = null;
        } else {
            $tmp = [];
            foreach ($allowed_targets as $target) {
                $discriminator = array_search($target, Attachment::ORM_DISCRIMINATOR_MAP, true);
                if ($discriminator !== false) {
                    $tmp[] = $discriminator;
                } else {
                    throw new \InvalidArgumentException("Invalid allowed target: $target. Allowed targets must be a class name of an Attachment subclass.");
                }
            }
            $this->allowed_targets = $tmp;
        }

        //Reset the cache
        $this->allowed_targets_parsed_cache = null;
        return $this;
    }

    /**
     * Checks if this attachment type is allowed for the given attachment target.
     * @param  Attachment|string  $attachment
     * @return bool
     */
    public function isAllowedForTarget(Attachment|string $attachment): bool
    {
        //If no restrictions are set, allow all targets
        if ($this->getAllowedTargets() === null) {
            return true;
        }

        //Iterate over all allowed targets and check if the attachment is an instance of any of them
        foreach ($this->getAllowedTargets() as $allowed_target) {
            if (is_a($attachment, $allowed_target, true)) {
                return true;
            }
        }

        return false;
    }
}
