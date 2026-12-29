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


namespace App\Entity\UserSystem;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\Serializer\Filter\PropertyFilter;
use App\Entity\Base\TimestampTrait;
use App\Entity\Contracts\TimeStampableInterface;
use App\Repository\UserSystem\ApiTokenRepository;
use App\State\CurrentApiTokenProvider;
use App\Validator\Constraints\Year2038BugWorkaround;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

#[ORM\Entity(repositoryClass: ApiTokenRepository::class)]
#[ORM\Table(name: 'api_tokens')]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['name', 'user'])]

#[ApiResource(
    uriTemplate: '/tokens/current.{_format}',
    description: 'A token used to authenticate API requests.',
    operations: [new Get(
        openapi: new Operation(summary: 'Get information about the API token that is currently used.'),
    )],
    normalizationContext: ['groups' => ['token:read', 'api:basic:read'], 'openapi_definition_name' => 'Read'],
    provider: CurrentApiTokenProvider::class,
)]
#[QueryParameter(key: 'properties', filter: new PropertyFilter())]
class ApiToken implements TimeStampableInterface
{

    use TimestampTrait;

    #[ORM\Id]
    #[ORM\Column(type: Types::INTEGER)]
    #[ORM\GeneratedValue]
    protected int $id;

    #[ORM\Column(type: Types::STRING)]
    #[Length(max: 255)]
    #[NotBlank]
    #[Groups('token:read')]
    protected string $name = '';

    #[Assert\NotNull]
    #[ORM\ManyToOne(inversedBy: 'api_tokens')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Groups('token:read')]
    private ?User $user = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups('token:read')]
    #[Year2038BugWorkaround]
    private ?\DateTimeImmutable $valid_until;

    /**
     * @var string The SHA-256 hash (as hex string) of the token. The token has 256 bits of entropy, so a fast unsalted hash is sufficient.
     */
    #[ORM\Column(type: Types::STRING, length: 64, unique: true)]
    private string $token_hash;

    #[ORM\Column(type: Types::STRING, length: 3, enumType: ApiTokenType::class)]
    private ApiTokenType $token_type;

    /**
     * @var string The last 4 characters of the token, so that users can identify it
     */
    #[ORM\Column(type: Types::STRING, length: 4)]
    private string $last_token_chars;

    /**
     * @var string|null The plain text token. This is never persisted, and therefore only available on newly created tokens.
     */
    private ?string $plain_token = null;

    #[ORM\Column(type: Types::SMALLINT, enumType: ApiTokenLevel::class)]
    #[Groups('token:read')]
    private ApiTokenLevel $level = ApiTokenLevel::READ_ONLY;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups('token:read')]
    private ?\DateTimeImmutable $last_time_used = null;

    public function __construct(ApiTokenType $tokenType = ApiTokenType::PERSONAL_ACCESS_TOKEN)
    {
        // Generate a rondom token on creation. The tokenType is 3 characters long (plus underscore), so the token is 68 characters long.
        $this->setPlainToken($tokenType->getTokenPrefix() . bin2hex(random_bytes(32)));

        //By default, tokens are valid for 1 year.
        $this->valid_until = new \DateTimeImmutable('+1 year');
    }

    /**
     * Returns the hash under which the given plain text token is stored in the database.
     */
    public static function hashToken(#[\SensitiveParameter] string $plain_token): string
    {
        return hash('sha256', $plain_token);
    }

    private function setPlainToken(#[\SensitiveParameter] string $plain_token): void
    {
        $this->plain_token = $plain_token;
        $this->token_hash = self::hashToken($plain_token);
        $this->token_type = ApiTokenType::getTypeFromToken($plain_token);
        $this->last_token_chars = substr($plain_token, -4);
    }

    public function getTokenType(): ApiTokenType
    {
        return $this->token_type;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): self
    {
        $this->user = $user;
        return $this;
    }

    public function getValidUntil(): ?\DateTimeImmutable
    {
        return $this->valid_until;
    }

    /**
     * Checks if the token is still valid.
     * @return bool
     */
    public function isValid(): bool
    {
        return $this->valid_until === null || $this->valid_until > new \DateTimeImmutable();
    }

    public function setValidUntil(?\DateTimeImmutable $valid_until): self
    {
        $this->valid_until = $valid_until;
        return $this;
    }

    /**
     * Returns the plain text token. Only its hash is stored, so this is only available on the object which was used to
     * create the token, and null if the token was loaded from the database.
     */
    public function getPlainToken(): ?string
    {
        return $this->plain_token;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    /**
     * Gets the last time the token was used to authenticate or null if it was never used.
     */
    public function getLastTimeUsed(): ?\DateTimeImmutable
    {
        return $this->last_time_used;
    }

    /**
     * Sets the last time the token was used to authenticate.
     * @return ApiToken
     */
    public function setLastTimeUsed(?\DateTimeImmutable $last_time_used): self
    {
        $this->last_time_used = $last_time_used;
        return $this;
    }

    public function getLevel(): ApiTokenLevel
    {
        return $this->level;
    }

    public function setLevel(ApiTokenLevel $level): self
    {
        $this->level = $level;
        return $this;
    }

    /**
     * Returns the last 4 characters of the token secret, which can be used to identify the token.
     * @return string
     */
    public function getLastTokenChars(): string
    {
        return $this->last_token_chars;
    }

}
