<?php

declare(strict_types=1);

namespace App\Tests\Security\OAuth;

use App\Entity\UserSystem\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Tokens reference users by name, so they must not survive, when the name gets free.
 */
#[Group('DB')]
final class OAuthUserCredentialsTest extends WebTestCase
{
    use OAuthFlowTrait;

    private function createUser(string $name): User
    {
        $user = (new User())->setName($name);
        $user->setPassword('unused');
        $user->setNeedPwChange(false);
        $user->setGroup($this->findUser('admin')->getGroup());
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    public static function removalProvider(): \Iterator
    {
        yield 'deleted' => [false];
        yield 'renamed' => [true];
    }

    #[DataProvider('removalProvider')]
    public function testNewUserWithSameNameDoesNotInheritTokens(bool $rename): void
    {
        $this->bootWithApp();
        $id = $this->createUser('reused_name')->getID();
        $token = $this->connect('reused_name');
        self::assertSame(200, $this->apiStatus($token['access_token']));

        $user = $this->em()->find(User::class, $id);
        $rename ? $user->setName('other_name') : $this->em()->remove($user);
        $this->em()->flush();
        $this->createUser('reused_name');

        self::assertSame(401, $this->apiStatus($token['access_token']));
        self::assertNull($this->requestToken(['grant_type' => 'refresh_token', 'refresh_token' => $token['refresh_token']]));
    }

    public function testOtherChangesKeepTokens(): void
    {
        $this->bootWithApp();
        $this->createUser('kept_name');
        $token = $this->connect('kept_name');

        $this->findUser('kept_name')->setFirstName('Changed');
        $this->em()->flush();

        self::assertSame(200, $this->apiStatus($token['access_token']));
    }
}
