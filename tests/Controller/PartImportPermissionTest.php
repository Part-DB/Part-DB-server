<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Parts\Category;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\Part;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Importing parts must not create data structures, which the user is not allowed to create.
 */
#[Group('slow')]
#[Group('DB')]
final class PartImportPermissionTest extends WebTestCase
{
    public static function permissionProvider(): \Iterator
    {
        yield 'allowed' => [true];
        yield 'forbidden' => [false];
    }

    #[DataProvider('permissionProvider')]
    public function testImportRequiresCreatePermission(bool $allowed): void
    {
        $client = static::createClient();
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->getPermissions()->setPermissionValue('parts', 'import', true);
        foreach (['categories', 'manufacturers', 'suppliers', 'storelocations'] as $permission) {
            $user->getPermissions()->setPermissionValue($permission, 'create', $allowed);
        }
        $em->flush();
        $client->loginUser($user);

        $file = sys_get_temp_dir().'/partdb_import_'.bin2hex(random_bytes(8)).'.csv';
        file_put_contents($file, "name;category;manufacturer;supplier;storelocation\n"
            ."Imported part;Parent->New category;New manufacturer;New supplier;New location\n");

        $crawler = $client->request('GET', '/en/parts/import');
        $input = $crawler->filter('input[type=file]');
        $form = $input->closest('form')->form();
        $form[$input->attr('name')]->upload($file);
        $client->submit($form);
        unlink($file);
        self::assertResponseIsSuccessful();

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $expected = [
            Part::class => 'Imported part',
            Category::class => 'New category',
            Manufacturer::class => 'New manufacturer',
            Supplier::class => 'New supplier',
            StorageLocation::class => 'New location',
        ];
        foreach ($expected as $class => $name) {
            self::assertSame($allowed, $em->getRepository($class)->findOneBy(['name' => $name]) !== null, $class);
        }
    }

    #[DataProvider('permissionProvider')]
    public function testNewCategoryOfFormRequiresCreatePermission(bool $allowed): void
    {
        $client = static::createClient();
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->getPermissions()->setPermissionValue('parts', 'import', true);
        $user->getPermissions()->setPermissionValue('categories', 'create', $allowed);
        $em->flush();
        $client->loginUser($user);

        $file = sys_get_temp_dir().'/partdb_import_'.bin2hex(random_bytes(8)).'.csv';
        file_put_contents($file, "name\nImported part\n");

        $crawler = $client->request('GET', '/en/parts/import');
        $input = $crawler->filter('input[type=file]');
        $form = $input->closest('form')->form();
        $form[$input->attr('name')]->upload($file);
        $values = $form->getPhpValues();
        $values['import']['part_category'] = '$%$New category';
        $client->request('POST', $form->getUri(), $values, $form->getPhpFiles());
        unlink($file);

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        self::assertSame($allowed, $em->getRepository(Category::class)->findOneBy(['name' => 'New category']) !== null);
        self::assertSame($allowed, $em->getRepository(Part::class)->findOneBy(['name' => 'Imported part']) !== null);
    }
}
