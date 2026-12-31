<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Mcp;

use App\DataFixtures\APITokenFixtures;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Currency;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Entity\UserSystem\User;
use App\Settings\AISettings\McpSettings;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Tests the write tools with real requests, as the arguments are validated against the schema of the tool there.
 */
#[Group('DB')]
#[Group('slow')]
final class McpPartWriteTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $sessionId;
    private int $partId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settings = $settingsManager->get(McpSettings::class);
        $settings->enabled = true;
        $settings->editingEnabled = true;
        $settingsManager->save(McpSettings::class);

        $this->partId = $this->createPart();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'part-db-write-test', 'version' => '1.0'],
        ]]);
        self::assertResponseIsSuccessful();
        $this->sessionId = (string) $this->client->getResponse()->headers->get('Mcp-Session-Id');
    }

    public function testChangesOfRejectedCallsAreNotSavedByLaterCalls(): void
    {
        $categoryId = $this->getPart()->getCategory()?->getID();
        $lotId = $this->firstLot()->getID();

        $responses = $this->send([
            $this->toolCall(2, 'update_part', ['id' => $this->partId, 'name' => '', 'description' => 'rejected', 'logComment' => 'rejected']),
            //This fails inside of a transaction, which closes the entity manager
            $this->toolCall(3, 'withdraw_part_stock', ['lotId' => $lotId, 'amount' => 500]),
            $this->toolCall(4, 'update_category', ['id' => $categoryId, 'comment' => 'accepted']),
        ]);

        $errors = array_column(array_map(static fn (array $response): array
            => ['id' => $response['id'], 'error' => $response['result']['isError'] ?? isset($response['error'])], $responses), 'error', 'id');
        self::assertSame([2 => true, 3 => true, 4 => false], $errors, json_encode($responses, JSON_THROW_ON_ERROR));

        $part = $this->getPart();
        self::assertSame('MCP write test', $part->getName());
        self::assertSame('', $part->getDescription());
        self::assertSame('accepted', $part->getCategory()?->getComment());
    }

    public function testOmittedFieldsOfNestedItemsStayUnchanged(): void
    {
        $orderdetail = $this->firstOrderdetail();
        $price = $orderdetail->getPricedetails()->first();

        $this->update(['orderdetails' => [['id' => $orderdetail->getID(), 'supplierPartNr' => 'NEW']]]);
        self::assertSame('NEW', $this->firstOrderdetail()->getSupplierPartNr());
        self::assertCount(1, $this->firstOrderdetail()->getPricedetails());

        $this->update(['orderdetails' => [['id' => $orderdetail->getID(), 'pricedetails' => [['id' => $price->getID(), 'minDiscountQuantity' => 10]]]]]);
        $changed = $this->firstOrderdetail()->getPricedetails()->first();
        self::assertSame(10.0, $changed->getMinDiscountQuantity());
        self::assertSame(1.5, $changed->getPrice()->toFloat());
        self::assertNotNull($changed->getCurrency());

        //An empty list still removes all of them
        $this->update(['orderdetails' => [['id' => $orderdetail->getID(), 'pricedetails' => []]]]);
        self::assertCount(0, $this->firstOrderdetail()->getPricedetails());
    }

    public function testNullClearsValues(): void
    {
        $parameter = $this->getPart()->getParameters()->first();
        $orderdetail = $this->firstOrderdetail();
        $this->update([
            'partLots' => [['id' => $this->firstLot()->getID(), 'storageLocationId' => null, 'ownerId' => null, 'description' => null]],
            'parameters' => [['id' => $parameter->getID(), 'valueMin' => null, 'unit' => null]],
            'orderdetails' => [['id' => $orderdetail->getID(), 'pricedetails' => [
                ['id' => $orderdetail->getPricedetails()->first()->getID(), 'currencyId' => null],
            ]]],
            'edaInfo' => null,
        ]);

        $lot = $this->firstLot();
        self::assertNull($lot->getStorageLocation());
        self::assertNull($lot->getOwner());
        self::assertSame('', $lot->getDescription());
        self::assertSame(5.0, $lot->getAmount());

        $parameter = $this->getPart()->getParameters()->first();
        self::assertSame('Resistance', $parameter->getName());
        self::assertNull($parameter->getValueMin());
        self::assertSame(2.0, $parameter->getValueTypical());
        self::assertSame('', $parameter->getUnit());

        self::assertNull($this->firstOrderdetail()->getPricedetails()->first()->getCurrency());
        self::assertNull($this->getPart()->getEdaInfo()->getReferencePrefix());
    }

    public function testTagsAreAListOfNames(): void
    {
        $this->update(['tags' => ['SMD', 'test']]);
        self::assertSame(['SMD', 'test'], $this->getPart()->getTagNames());

        //The format of Part-DB 2.x and names with a comma are rejected, and must not remove the existing tags
        foreach (['Resistor,THT', ['Resistor,THT']] as $invalid) {
            $response = $this->send($this->toolCall(3, 'update_part', ['id' => $this->partId, 'tags' => $invalid]));
            self::assertTrue(isset($response['error']) || ($response['result']['isError'] ?? false), json_encode($response, JSON_THROW_ON_ERROR));
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            self::assertSame(['SMD', 'test'], $this->getPart()->getTagNames());
        }

        $this->update(['tags' => null]);
        self::assertSame([], $this->getPart()->getTagNames());
    }

    public static function invalidArgumentsProvider(): iterable
    {
        yield 'unknown field' => ['update_part', ['descriptoin' => 'test'], 'descriptoin'];
        yield 'unknown nested field' => ['update_part', ['parameters' => [['name' => 'Voltage', 'typicalValue' => 5]]], 'typicalValue'];
        yield 'invalid price' => ['update_part', ['orderdetails' => [['supplierId' => 1, 'pricedetails' => [['price' => '1,50 EUR']]]]], '1,50 EUR'];
        yield 'missing price' => ['update_part', ['orderdetails' => [['supplierId' => 1, 'pricedetails' => [['minDiscountQuantity' => 1]]]]], 'needs a price'];
        yield 'missing supplier' => ['update_part', ['orderdetails' => [['supplierPartNr' => '1']]], 'needs a supplierId'];
        yield 'invalid regex in advanced search' => ['advanced_search_parts', ['name' => ['operator' => 'REGEX', 'value' => '(']], 'regular expression is invalid'];
        yield 'invalid regex in keyword search' => ['search_parts', ['keyword' => '(', 'regex' => true], 'regular expression is invalid'];
    }

    #[DataProvider('invalidArgumentsProvider')]
    public function testInvalidArgumentsAreExplained(string $tool, array $arguments, string $message): void
    {
        //The tests run inside of a transaction, in which PostgreSQL rejects all further queries after a failed one
        if ($message === 'regular expression is invalid'
            && self::getContainer()->get(EntityManagerInterface::class)->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Can not be tested inside of a transaction on PostgreSQL');
        }

        if ($tool === 'update_part') {
            $arguments['id'] = $this->partId;
        }

        $response = $this->send($this->toolCall(2, $tool, $arguments));

        self::assertTrue(isset($response['error']) || ($response['result']['isError'] ?? false));
        self::assertStringContainsString($message, json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function testToolsDescribeNestedFieldsAndAreMarkedAsDestructive(): void
    {
        $response = $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
        $tools = array_column($response['result']['tools'], null, 'name');

        $schema = $tools['update_part']['inputSchema'];
        self::assertFalse($schema['additionalProperties']);
        foreach (['partLots' => 'storageLocationId', 'parameters' => 'valueTypical', 'orderdetails' => 'supplierPartNr', 'associatedPartsAsOwner' => 'otherPartId'] as $collection => $field) {
            $items = $schema['properties'][$collection]['items'];
            self::assertArrayHasKey($field, $items['properties'], $collection);
            self::assertArrayNotHasKey('providedFields', $items['properties'], $collection);
            self::assertFalse($items['additionalProperties'], $collection);
        }
        self::assertArrayHasKey('price', $schema['properties']['orderdetails']['items']['properties']['pricedetails']['items']['properties']);

        foreach ($tools as $name => $tool) {
            if (str_starts_with($name, 'update_') || str_starts_with($name, 'delete_')) {
                self::assertTrue($tool['annotations']['destructiveHint'], $name);
            }
        }
    }

    private function createPart(): int
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $lot = new PartLot();
        $lot->setAmount(5);
        $lot->setDescription('lot');
        $lot->setStorageLocation($em->getRepository(StorageLocation::class)->findOneBy([]));
        $lot->setOwner($em->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $parameter = new PartParameter();
        $parameter->setName('Resistance');
        $parameter->setUnit('Ohm');
        $parameter->setValueMin(1);
        $parameter->setValueTypical(2);

        $currency = new Currency();
        $currency->setName('MCP currency');
        $currency->setIsoCode('USD');
        $em->persist($currency);

        $price = new Pricedetail();
        $price->setPrice(BigDecimal::of('1.5'));
        $price->setCurrency($currency);
        $price->setMinDiscountQuantity(1);
        $orderdetail = new Orderdetail();
        $orderdetail->setSupplier($em->getRepository(Supplier::class)->findOneBy([]));
        $orderdetail->setSupplierpartnr('OLD');
        $orderdetail->addPricedetail($price);

        $part = new Part();
        $part->setName('MCP write test');
        $part->setCategory($em->getRepository(Category::class)->findOneBy([]));
        $part->addPartLot($lot);
        $part->addParameter($parameter);
        $part->addOrderdetail($orderdetail);
        $part->getEdaInfo()->setReferencePrefix('R');
        $em->persist($part);
        $em->flush();

        return (int) $part->getID();
    }

    private function getPart(): Part
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $part = $em->find(Part::class, $this->partId);
        self::assertInstanceOf(Part::class, $part);

        return $part;
    }

    private function firstLot(): PartLot
    {
        $lot = $this->getPart()->getPartLots()->first();
        self::assertInstanceOf(PartLot::class, $lot);

        return $lot;
    }

    private function firstOrderdetail(): Orderdetail
    {
        $orderdetail = $this->getPart()->getOrderdetails()->first();
        self::assertInstanceOf(Orderdetail::class, $orderdetail);

        return $orderdetail;
    }

    private function update(array $arguments): void
    {
        $response = $this->send($this->toolCall(2, 'update_part', ['id' => $this->partId] + $arguments));
        self::assertFalse($response['result']['isError'] ?? isset($response['error']), json_encode($response, JSON_THROW_ON_ERROR));
    }

    private function toolCall(int $id, string $tool, array $arguments): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]];
    }

    private function send(array $payload): array
    {
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_AUTHORIZATION' => 'Bearer '.APITokenFixtures::TOKEN_ADMIN,
        ];
        if (isset($this->sessionId)) {
            $server['HTTP_MCP_SESSION_ID'] = $this->sessionId;
        }

        $this->client->request('POST', '/mcp', server: $server, content: json_encode($payload, JSON_THROW_ON_ERROR));

        $content = (string) $this->client->getResponse()->getContent();
        if (preg_match('/^data:\s*(.+)$/m', $content, $matches)) {
            $content = $matches[1];
        }

        return json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    }
}
