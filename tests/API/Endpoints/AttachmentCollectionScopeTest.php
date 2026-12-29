<?php

declare(strict_types=1);

namespace App\Tests\API\Endpoints;

use App\DataFixtures\GroupFixtures;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Attachments\UserAttachment;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\ApiToken;
use App\Entity\UserSystem\ApiTokenLevel;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use App\Tests\API\AuthenticatedApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ensures that the attachment collection only contains attachments of elements the user is allowed to read.
 */
final class AttachmentCollectionScopeTest extends AuthenticatedApiTestCase
{
    private const PRIVATE_URL = 'https://example.invalid/private-user-document.pdf';

    public function testCollectionIsRestrictedToReadableElements(): void
    {
        $client = static::createClient();
        $container = static::getContainer();
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);

        //A user in the built-in read-only group, which has no users.read permission
        $group = $em->getRepository(Group::class)->findOneBy(['name' => 'readonly']);
        self::assertNotNull($group);
        $reader = new User();
        $reader->setName('scope_reader');
        $reader->setNeedPwChange(false);
        $reader->setPassword('invalid');
        $reader->setGroup($group);
        $container->get(PermissionManager::class)->setPermission($reader, 'api', 'access_api', true);
        $em->persist($reader);

        $token = new ApiToken();
        $token->setUser($reader);
        $token->setLevel(ApiTokenLevel::READ_ONLY);
        $token->setName('scope-test');
        $em->persist($token);

        $type = $em->getRepository(AttachmentType::class)->findOneBy([]);
        self::assertNotNull($type);

        //An attachment of another user (not readable) and one of a part (readable)
        $admin = $em->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $userAttachment = new UserAttachment();
        $userAttachment->setName('private_user_attachment');
        $userAttachment->setExternalPath(self::PRIVATE_URL);
        $userAttachment->setAttachmentType($type);
        $userAttachment->setElement($admin);
        $em->persist($userAttachment);

        $partAttachment = new PartAttachment();
        $partAttachment->setName('visible_part_attachment');
        $partAttachment->setAttachmentType($type);
        $partAttachment->setElement($em->getRepository(Part::class)->findOneBy([]));
        $em->persist($partAttachment);
        $em->flush();

        //The restricted user must not see the user attachment, but the part attachment
        $content = $client->request('GET', '/api/attachments?itemsPerPage=100', ['headers' => ['authorization' => 'Token '.$token->getPlainToken()]])->getContent();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('visible_part_attachment', $content);
        self::assertStringNotContainsString('private_user_attachment', $content);
        self::assertStringNotContainsString(self::PRIVATE_URL, $content);

        //The admin still sees both
        $content = $client->request('GET', '/api/attachments?itemsPerPage=100', ['headers' => ['authorization' => 'Token '.\App\DataFixtures\APITokenFixtures::TOKEN_ADMIN]])->getContent();
        self::assertStringContainsString('visible_part_attachment', $content);
        self::assertStringContainsString('private_user_attachment', $content);
    }
}
