<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Clear existing BOM" must only remove the old entries, when the new ones are saved.
 */
#[Group('slow')]
#[Group('DB')]
final class ProjectBomImportTest extends WebTestCase
{
    private const PCB_HEADER = "Id;Designator;Package;Quantity;Designation;Supplier and ref\n";

    private KernelBrowser $client;
    private int $projectId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->em();
        $this->client->loginUser($em->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $project = (new Project())->setName('BOM import project');
        $project->addBomEntry((new ProjectBOMEntry())->setName('10k (R_0805)')->setQuantity(5));
        $em->persist($project);
        $em->flush();
        $this->projectId = $project->getID();
    }

    private function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class);
    }

    private function upload(string $type, string $content): void
    {
        $file = sys_get_temp_dir().'/partdb_bom_'.bin2hex(random_bytes(8)).'.csv';
        file_put_contents($file, $content);

        $crawler = $this->client->request('GET', "/en/project/$this->projectId/import_bom");
        $form = $crawler->filter('input[type=file]')->closest('form')->form();
        $form['form[file]']->upload($file);
        $form['form[type]'] = $type;
        $form['form[clear_existing_bom]']->tick();
        $this->client->submit($form);
        unlink($file);
    }

    /**
     * @return array<string, float> The quantities of the BOM entries by their names
     */
    private function bom(): array
    {
        $this->em()->clear();
        $result = [];
        foreach ($this->em()->find(Project::class, $this->projectId)->getBomEntries() as $entry) {
            $result[$entry->getName()] = $entry->getQuantity();
        }

        return $result;
    }

    public static function rejectedProvider(): \Iterator
    {
        yield 'unparsable file' => ["wrong;header\n1;2\n"];
        yield 'failing validation' => [self::PCB_HEADER."1;R1;R_0805;1;1k;\n2;R2;R_0805;1;1k;\n"];
    }

    #[DataProvider('rejectedProvider')]
    public function testRejectedImportKeepsExistingEntries(string $content): void
    {
        $this->upload('kicad_pcbnew', $content);

        self::assertResponseIsSuccessful();
        self::assertSame(['10k (R_0805)' => 5.0], $this->bom());
    }

    public function testImportReplacesExistingEntries(): void
    {
        //The new entry has the same name as the old one, which must not be considered a duplicate
        $this->upload('kicad_pcbnew', self::PCB_HEADER."1;R1;R_0805;1;10k;\n");

        self::assertResponseRedirects();
        self::assertSame(['10k (R_0805)' => 1.0], $this->bom());
    }

    public function testFieldMappingOnlyReplacesEntriesOnImport(): void
    {
        $this->upload('generic_csv', "Designator,Quantity,Value,Package\nR1,1,10k,R_0805\n");

        self::assertResponseRedirects("/en/project/$this->projectId/import_bom/map_fields");
        //Nothing must be removed, before the fields are mapped
        self::assertSame(['10k (R_0805)' => 5.0], $this->bom());

        $crawler = $this->client->request('GET', "/en/project/$this->projectId/import_bom/map_fields");
        $form = $crawler->filter('select[name="form[delimiter]"]')->closest('form')->form();
        foreach (['Designator', 'Quantity', 'Value', 'Package'] as $field) {
            $form["form[mapping_$field]"] = $field;
        }
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertSame(['10k (R_0805)' => 1.0], $this->bom());
    }

    public function testFieldMappingWithNonLatinHeaders(): void
    {
        //All of these headers are the same without the special characters
        $this->upload('generic_csv', "位号,数量,名称\n\"R1,R2,R3\",3,10k\n");
        $crawler = $this->client->request('GET', "/en/project/$this->projectId/import_bom/map_fields");
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('select[name="form[delimiter]"]')->closest('form')->form();
        $targets = ['位号' => 'Designator', '数量' => 'Quantity', '名称' => 'Value'];
        foreach ($targets as $field => $target) {
            $form[$crawler->filter('select[data-field="'.$field.'"]')->attr('name')] = $target;
        }
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertSame([3.0], array_values($this->bom()));
    }

    public function testFieldPrioritiesAreUsed(): void
    {
        $this->upload('generic_csv', "Designator,Quantity,Value,Part Name\nR1,1,first,second\n");
        $crawler = $this->client->request('GET', "/en/project/$this->projectId/import_bom/map_fields");

        $form = $crawler->filter('select[name="form[delimiter]"]')->closest('form')->form();
        foreach (['Designator' => 'Designator', 'Quantity' => 'Quantity', 'Value' => 'Value', 'Part_Name' => 'Value'] as $field => $target) {
            $form["form[mapping_$field]"] = $target;
        }
        //Without the priority, the first column would be used
        $form['priority_Part_Name'] = '1';
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertSame(['second'], array_keys($this->bom()));
    }
}
