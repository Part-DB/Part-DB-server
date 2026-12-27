<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataTables\ProjectBomEntriesDataTable;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Exceptions\StockConflictException;
use App\Helpers\Projects\ProjectBuildRequest;
use App\Services\ImportExportSystem\BOMImporter;
use App\Services\ProjectSystem\ProjectBuildHelper;
use Doctrine\ORM\EntityManagerInterface;
use Omines\DataTablesBundle\Column\AbstractColumn;
use Omines\DataTablesBundle\DataTableFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use App\Entity\UserSystem\User;

final class ProjectControllerTest extends WebTestCase
{
    private EntityManagerInterface $entityManager;

    private KernelBrowser $client;

    /**
     * @var list<object>
     */
    private array $entitiesToRemove = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();

        $this->entityManager = self::getContainer()->get(
            EntityManagerInterface::class
        );

        $user = $this->entityManager
            ->getRepository(User::class)
            ->findOneBy(['name' => 'admin']);

        $this->assertInstanceOf(
            User::class,
            $user,
            'The admin fixture user was not found.'
        );

        $this->client->loginUser($user);
        $this->client->catchExceptions(false);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->entitiesToRemove) as $entity) {
            if ($this->entityManager->contains($entity)) {
                $this->entityManager->remove($entity);
            }
        }

        $this->entityManager->flush();
        $this->entitiesToRemove = [];

        parent::tearDown();
    }

    public function testExportBOMAsCSV(): void
    {
        $project = $this->createProject('Controller CSV Export Test');

        $this->createBOMEntry(
            $project,
            '10k resistor',
            'R1,R2',
            2.0,
            'Generic resistor'
        );

        $this->createBOMEntry(
            $project,
            '100nF capacitor',
            'C1',
            1.0,
            'Ceramic capacitor'
        );

        $this->entityManager->flush();

        $this->client->request(
            'POST',
            sprintf(
                '/en/project/%d/bom/export',
                $project->getID()
            ),
            $this->getDataTableRequest([
                'quantity',
                'name',
                'description',
                'mountnames',
            ], [
                'BOM Qty.',
                'Name',
                'Description',
                'Mount names',
            ])
        );

        $response = $this->client->getResponse();

        $this->assertTrue(
            $response->isSuccessful(),
            sprintf(
                'The CSV export request failed with HTTP %d.',
                $response->getStatusCode()
            )
        );

        $this->assertSame(
            'text/csv; charset=UTF-8',
            $response->headers->get('Content-Type')
        );

        $contentDisposition = (string) $response->headers->get(
            'Content-Disposition'
        );

        $this->assertStringContainsString(
            'attachment',
            $contentDisposition
        );

        $this->assertStringContainsString(
            '.csv',
            $contentDisposition
        );

        $content = $response->getContent();

        $this->assertNotFalse($content);

        /*
         * Parse the generated CSV so the test verifies the exported data rather
         * than depending on the exact quoting produced by Symfony's CSV encoder.
         */
        $stream = fopen('php://memory', 'r+');

        $this->assertIsResource($stream);

        fwrite($stream, $content);
        rewind($stream);

        $header = fgetcsv(
            $stream,
            separator: ';',
            enclosure: '"',
            escape: ''
        );

        fclose($stream);

        $this->assertSame(
            [
                'BOM Qty.',
                'Name',
                'Description',
                'Mount names',
            ],
            $header
        );

        $this->assertStringContainsString('10k resistor', $content);
        $this->assertStringContainsString('Generic resistor', $content);
        $this->assertStringContainsString('R1, R2', $content);
        $this->assertStringContainsString('100nF capacitor', $content);
        $this->assertStringContainsString('Ceramic capacitor', $content);
    }

    public function testTheCommentOfPartEntriesIsShownAndExported(): void
    {
        $project = $this->createProject('BOM comment column test');

        $part = new Part();
        $part->setName('BOM comment test part');
        $part->setCategory(
            $this->entityManager->getRepository(Category::class)->findOneBy([])
        );
        $this->entityManager->persist($part);

        $partEntry = $this->createBOMEntry($project, '', 'C1, C4', 2.0, 'Footprint variant: 0603');
        $partEntry->setPart($part);

        //For entries without a part, the comment is already the description
        $this->createBOMEntry($project, 'Unlinked entry', 'R1', 1.0, 'Generic resistor');

        $this->entityManager->flush();
        $this->entitiesToRemove[] = $part;

        $this->client->request(
            'POST',
            sprintf('/en/project/%d/info', $project->getID()),
            $this->getDataTableRequest([], [])
        );
        $this->assertResponseIsSuccessful();
        $rows = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];
        $comments = array_column($rows, 'comment');
        $this->assertCount(2, $comments);
        $this->assertCount(1, array_filter($comments, static fn (string $c): bool => str_contains($c, 'Footprint variant: 0603')));
        $this->assertCount(0, array_filter($comments, static fn (string $c): bool => str_contains($c, 'Generic resistor')));

        $this->client->request(
            'POST',
            sprintf('/en/project/%d/bom/export', $project->getID()),
            $this->getDataTableRequest(['mountnames', 'comment'], ['Mount names', 'Notes'])
        );
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringStartsWith('"Mount names";Notes', $content);
        $this->assertStringContainsString('Footprint variant: 0603', $content);
        $this->assertStringNotContainsString('Generic resistor', $content);
    }

    public function testTheCommentColumnDoesNotShiftTheSavedOrderingOfOtherColumns(): void
    {
        $project = $this->createProject('BOM column order test');
        $this->entityManager->flush();

        $table = self::getContainer()->get(DataTableFactory::class)
            ->createFromType(ProjectBomEntriesDataTable::class, ['project' => $project]);
        $names = array_map(static fn (AbstractColumn $column): string => $column->getName(), $table->getColumns());

        //The browsers save the ordering of the table by the column index, so the column must come after the sortable ones
        $this->assertSame(['lastModified', 'comment', 'edit'], array_slice($names, -3));
    }

    public function testExportBOMIgnoresPagination(): void
    {
        $project = $this->createProject(
            'Controller Unpaginated CSV Export Test'
        );

        for ($index = 1; $index <= 11; ++$index) {
            $this->createBOMEntry(
                $project,
                sprintf('Pagination test part %02d', $index),
                sprintf('R%d', $index),
                1.0,
                ''
            );
        }

        $this->entityManager->flush();

        $request = $this->getDataTableRequest(
            ['name'],
            ['Name']
        );

        /*
         * Simulate the browser currently displaying the second page with
         * ten rows per page. The controller must override these values.
         */
        $request['start'] = 10;
        $request['length'] = 10;

        $this->client->request(
            'POST',
            sprintf(
                '/en/project/%d/bom/export',
                $project->getID()
            ),
            $request
        );

        $response = $this->client->getResponse();

        $this->assertTrue(
            $response->isSuccessful(),
            sprintf(
                'The CSV export request failed with HTTP %d.',
                $response->getStatusCode()
            )
        );

        $content = $response->getContent();

        $this->assertNotFalse($content);

        $rows = preg_split('/\R/', trim($content));

        $this->assertIsArray($rows);

        $rows = array_values(array_filter(
            $rows,
            static fn(string $row): bool => $row !== ''
        ));

        /*
         * One heading row plus all eleven BOM entries. If pagination were
         * applied, only one data row from the second page would be present.
         */
        $this->assertCount(12, $rows);

        $this->assertStringContainsString(
            'Pagination test part 01',
            $content
        );

        $this->assertStringContainsString(
            'Pagination test part 11',
            $content
        );
    }

    public function testExportBOMPreservesCurrentSortOrder(): void
    {
        $project = $this->createProject(
            'Controller Sorted CSV Export Test'
        );

        $this->createBOMEntry(
            $project,
            'Lower quantity component',
            'U1',
            1.0,
            ''
        );

        $this->createBOMEntry(
            $project,
            'Higher quantity component',
            'U2',
            5.0,
            ''
        );

        $this->entityManager->flush();

        $request = $this->getDataTableRequest(
            [
                'quantity',
                'name',
            ],
            [
                'BOM Qty.',
                'Name',
            ]
        );

        /*
         * Quantity is column index 2 in ProjectBomEntriesDataTable.
         */
        $request['order'] = [
            [
                'column' => 2,
                'dir' => 'desc',
                'name' => '',
            ],
        ];

        $this->client->request(
            'POST',
            sprintf(
                '/en/project/%d/bom/export',
                $project->getID()
            ),
            $request
        );

        $response = $this->client->getResponse();

        $this->assertTrue(
            $response->isSuccessful(),
            sprintf(
                'The CSV export request failed with HTTP %d.',
                $response->getStatusCode()
            )
        );

        $content = $response->getContent();

        $this->assertNotFalse($content);

        $higherPosition = strpos(
            $content,
            'Higher quantity component'
        );

        $lowerPosition = strpos(
            $content,
            'Lower quantity component'
        );

        $this->assertNotFalse($higherPosition);
        $this->assertNotFalse($lowerPosition);

        $this->assertLessThan(
            $lowerPosition,
            $higherPosition,
            'The CSV did not preserve descending quantity order.'
        );
    }

    public function testExportBOMRequiresExportColumns(): void
    {
        $project = $this->createProject(
            'Controller Missing Columns CSV Export Test'
        );

        $this->createBOMEntry(
            $project,
            'Missing columns test entry',
            'U1',
            1.0,
            ''
        );

        $this->entityManager->flush();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'No columns were specified for BOM export.'
        );

        $this->client->request(
            'POST',
            sprintf(
                '/en/project/%d/bom/export',
                $project->getID()
            ),
            [
                '_dt' => 'dt',
                'draw' => 1,
                'start' => 0,
                'length' => 10,
                'search' => [
                    'value' => '',
                    'regex' => false,
                ],
            ]
        );
    }

    #[DataProvider('projectBOMCsvProvider')]
    public function testProjectMetadataEditDoesNotRenderTheCompleteBOM(string $filename, int $expectedEntries): void
    {
        $project = $this->createProject(sprintf('Large project metadata edit test %d', $expectedEntries));
        $importer = self::getContainer()->get(BOMImporter::class);

        $entries = $importer->importFileIntoProject(
            new File(dirname(__DIR__) . '/assets/project_bom/issue_911/' . $filename),
            $project,
            ['type' => 'kicad_pcbnew']
        );

        $this->entityManager->flush();
        $this->assertCount($expectedEntries, $entries);

        $crawler = $this->client->request(
            'GET',
            sprintf('/en/project/%d/edit', $project->getID())
        );

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertSame(
            0,
            $crawler->filter('[name^="project_admin_form[bom_entries]"]')->count(),
            'Project metadata editing must not render every BOM entry.'
        );

        $form = $crawler->filter('form[name="project_admin_form"]')->form([
            'project_admin_form[name]' => sprintf('Large project metadata edit test %d renamed', $expectedEntries),
        ]);
        $this->client->submit($form);

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $updatedProject = $this->entityManager->getRepository(Project::class)->find($project->getID());
        $this->assertInstanceOf(Project::class, $updatedProject);
        $this->assertSame(sprintf('Large project metadata edit test %d renamed', $expectedEntries), $updatedProject->getName());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function projectBOMCsvProvider(): iterable
    {
        yield '100 BOM entries' => ['Parts_0100.csv', 100];
        yield '200 BOM entries' => ['Parts_0200.csv', 200];
        yield '500 BOM entries' => ['Parts_0500.csv', 500];
        yield '1000 BOM entries' => ['Parts_1000.csv', 1000];
        yield '1400 BOM entries' => ['Parts_1400.csv', 1400];
        yield '1500 BOM entries' => ['Parts_1500.csv', 1500];
    }

    public function testBOMEntriesCanBeEditedSeparately(): void
    {
        $project = $this->createProject('Separate BOM edit test');
        $entry = $this->createBOMEntry($project, 'Original BOM entry', 'R1', 1.0, '');
        $this->entityManager->flush();

        $crawler = $this->client->request(
            'GET',
            sprintf('/en/project/%d/bom/%d/edit', $project->getID(), $entry->getID())
        );

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $formCrawler = $crawler->filterXPath('//form[.//input[@name="bom_entry_edit[bom_entry][name]"]]');
        $this->assertCount(1, $formCrawler);
        $form = $formCrawler->form();
        $nameField = $formCrawler->filter('input[name$="[name]"]')->first()->attr('name');
        $this->assertIsString($nameField);
        $form->setValues([
            $nameField => 'Changed BOM entry',
        ]);
        $this->client->submit($form);

        $this->assertTrue($this->client->getResponse()->isRedirect());
        $updatedEntry = $this->entityManager->getRepository(ProjectBOMEntry::class)->find($entry->getID());
        $this->assertInstanceOf(ProjectBOMEntry::class, $updatedEntry);
        $this->assertSame('Changed BOM entry', $updatedEntry->getName());
    }

    public function testBOMEntriesCanBeDeletedSeparately(): void
    {
        $project = $this->createProject('Separate BOM delete test');
        $entry = $this->createBOMEntry($project, 'BOM entry to delete', 'R1', 1.0, '');
        $this->entityManager->flush();

        $crawler = $this->client->request(
            'GET',
            sprintf('/en/project/%d/bom/%d/edit', $project->getID(), $entry->getID())
        );

        $this->client->submit($crawler->filter('form')->last()->form());

        $this->assertTrue($this->client->getResponse()->isRedirect());
        $this->assertSame(
            0,
            (int) $this->entityManager->createQuery(
                'SELECT COUNT(bom_entry.id) FROM App\\Entity\\ProjectSystem\\ProjectBOMEntry bom_entry WHERE bom_entry.id = :id'
            )->setParameter('id', $entry->getID())->getSingleScalarResult()
        );
    }

    /**
     * Creates a project with a builds part and one BOM entry (needing 1 piece per build) with a lot of 10 pieces.
     * @return array{0: Project, 1: PartLot, 2: Part} The project, the component lot and the builds part
     */
    private function createBuildableProject(?User $componentLotOwner = null): array
    {
        $category = $this->entityManager->getRepository(Category::class)->findOneBy([]);
        $this->assertInstanceOf(Category::class, $category);

        $project = $this->createProject('Build permission test');

        $component = new Part();
        $component->setName('Build component');
        $component->setCategory($category);
        $componentLot = new PartLot();
        $componentLot->setAmount(10);
        $componentLot->setOwner($componentLotOwner);
        $component->addPartLot($componentLot);
        $this->entityManager->persist($component);

        $buildPart = new Part();
        $buildPart->setName('Build part');
        $buildPart->setCategory($category);
        $project->setBuildPart($buildPart);
        $this->entityManager->persist($buildPart);

        $entry = $this->createBOMEntry($project, 'Component', 'R1', 1.0, '');
        $entry->setPart($component);
        $project->addBomEntry($entry);

        $this->entityManager->flush();
        //Parts must be removed after the project (and its BOM entries), as they are referenced by them
        array_unshift($this->entitiesToRemove, $component, $buildPart);

        return [$project, $componentLot, $buildPart];
    }

    private function getOtherUser(): User
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['name' => 'user']);
        $this->assertInstanceOf(User::class, $user);

        return $user;
    }

    public function testBuildCannotAddToLotOwnedByOtherUser(): void
    {
        [$project, , $buildPart] = $this->createBuildableProject();
        $foreignLot = new PartLot();
        $foreignLot->setAmount(0);
        $foreignLot->setOwner($this->getOtherUser());
        $buildPart->addPartLot($foreignLot);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', sprintf('/en/project/%d/build?n=1', $project->getID()));
        $form = $crawler->filter('form[name="project_build"]')->form();
        $form['project_build[addBuildsToBuildsPart]']->tick();
        $form['project_build[buildsPartLot]']->setValue((string) $foreignLot->getID());

        try {
            $this->client->submit($form);
            $this->fail('Adding stock to a lot owned by another user must be denied.');
        } catch (AccessDeniedException) {
            //Expected
        }

        $this->entityManager->clear();
        $this->assertSame(0.0, $this->entityManager->find(PartLot::class, $foreignLot->getID())->getAmount());
    }

    public function testBuildDoesNotWithdrawFromLotOwnedByOtherUser(): void
    {
        [$project, $componentLot] = $this->createBuildableProject($this->getOtherUser());

        $crawler = $this->client->request('GET', sprintf('/en/project/%d/build?n=1', $project->getID()));
        $form = $crawler->filter('form[name="project_build"]')->form();
        //The default form must not withdraw from the foreign lot (its field is disabled, but prefilled)
        $form['project_build[dontCheckQuantity]']->tick();
        $form['project_build[addBuildsToBuildsPart]']->untick();
        $this->client->submit($form);

        $this->entityManager->clear();
        $this->assertSame(10.0, $this->entityManager->find(PartLot::class, $componentLot->getID())->getAmount());
    }

    public function testBuildWithoutAddingBuildsDoesNotCreateLot(): void
    {
        [$project, $componentLot, $buildPart] = $this->createBuildableProject();

        $crawler = $this->client->request('GET', sprintf('/en/project/%d/build?n=1', $project->getID()));
        $form = $crawler->filter('form[name="project_build"]')->form();
        $form['project_build[addBuildsToBuildsPart]']->untick();
        $this->client->submit($form);
        $this->assertTrue($this->client->getResponse()->isRedirect());

        $this->entityManager->clear();
        $this->assertSame(9.0, $this->entityManager->find(PartLot::class, $componentLot->getID())->getAmount());
        $this->assertCount(0, $this->entityManager->find(Part::class, $buildPart->getID())->getPartLots());
    }

    public function testBuildAddsToNewLot(): void
    {
        [$project, $componentLot, $buildPart] = $this->createBuildableProject();

        $crawler = $this->client->request('GET', sprintf('/en/project/%d/build?n=1', $project->getID()));
        $form = $crawler->filter('form[name="project_build"]')->form();
        $form['project_build[addBuildsToBuildsPart]']->tick();
        $this->client->submit($form);
        $this->assertTrue($this->client->getResponse()->isRedirect());

        $this->entityManager->clear();
        $this->assertSame(9.0, $this->entityManager->find(PartLot::class, $componentLot->getID())->getAmount());
        $lots = $this->entityManager->find(Part::class, $buildPart->getID())->getPartLots();
        $this->assertCount(1, $lots);
        $this->assertSame(1.0, $lots->first()->getAmount());
    }

    public function testBuildIsRefusedIfTheBuildsCanNotBeAddedToTheChosenLot(): void
    {
        [$project, $componentLot, $buildPart] = $this->createBuildableProject();
        $storageLocation = new StorageLocation();
        $storageLocation->setName('Full build storage location');
        $storageLocation->setIsFull(true);
        $this->entityManager->persist($storageLocation);
        $fullLot = new PartLot();
        $fullLot->setAmount(2);
        $fullLot->setStorageLocation($storageLocation);
        $buildPart->addPartLot($fullLot);
        $this->entityManager->flush();
        //Removed after the parts (and their lots)
        array_unshift($this->entitiesToRemove, $storageLocation);

        $crawler = $this->client->request('GET', sprintf('/en/project/%d/build?n=1', $project->getID()));
        $form = $crawler->filter('form[name="project_build"]')->form();
        $form['project_build[addBuildsToBuildsPart]']->tick();
        $form['project_build[buildsPartLot]']->setValue((string) $fullLot->getID());
        $this->client->submit($form);

        //The form validation refuses the build (instead of an error page) and tells the user why
        $this->assertFalse($this->client->getResponse()->isRedirect());
        $this->assertStringContainsString(
            self::getContainer()->get('translator')->trans('validator.part_lot.location_full', [], 'validators'),
            html_entity_decode($this->client->getResponse()->getContent())
        );
        $this->entityManager->clear();
        $this->assertSame(10.0, $this->entityManager->find(PartLot::class, $componentLot->getID())->getAmount());
        $this->assertSame(2.0, $this->entityManager->find(PartLot::class, $fullLot->getID())->getAmount());
        $this->entitiesToRemove = array_map(fn (object $entity): ?object => $this->entityManager->find($entity::class, $entity->getID()), $this->entitiesToRemove);
    }

    public function testDoBuildAndSaveSavesTheBuild(): void
    {
        [$project, $componentLot] = $this->createBuildableProject();

        $request = new ProjectBuildRequest($project, 1);
        $request->setAddBuildsToBuildsPart(false);

        $error = self::getContainer()->get(ProjectBuildHelper::class)->doBuildAndSave($request);

        $this->assertNull($error);
        $this->entityManager->clear();
        $this->assertSame(9.0, $this->entityManager->find(PartLot::class, $componentLot->getID())->getAmount());
        $this->entitiesToRemove = array_map(fn (object $entity): ?object => $this->entityManager->find($entity::class, $entity->getID()), $this->entitiesToRemove);
    }

    public function testDoBuildAndSaveRefusesIfTheBuildsLotWasMovedToAnotherPart(): void
    {
        [$project, $componentLot, $buildPart] = $this->createBuildableProject();
        $buildsLot = new PartLot();
        $buildsLot->setAmount(2);
        $buildPart->addPartLot($buildsLot);
        $this->entityManager->flush();

        $request = new ProjectBuildRequest($project, 1);
        $request->setAddBuildsToBuildsPart(true);
        $request->setBuildsPartLot($buildsLot);

        //Another request moves the lot to another part in the meantime. The loaded lot does not know about it.
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('UPDATE part_lots SET id_part = ? WHERE id = ?', [$componentLot->getPart()->getID(), $buildsLot->getID()]);

        try {
            self::getContainer()->get(ProjectBuildHelper::class)->doBuildAndSave($request);
            $this->fail('The build should have been refused');
        } catch (StockConflictException) {
            //Expected
        }

        //Nothing was withdrawn or added
        $this->entityManager->clear();
        $this->assertSame(10.0, $this->entityManager->find(PartLot::class, $componentLot->getID())->getAmount());
        $this->assertSame(2.0, $this->entityManager->find(PartLot::class, $buildsLot->getID())->getAmount());

        //Back to the builds part, so that the test data can be removed again
        $connection->executeStatement('UPDATE part_lots SET id_part = ? WHERE id = ?', [$buildPart->getID(), $buildsLot->getID()]);
        $this->entitiesToRemove = array_map(fn (object $entity): ?object => $this->entityManager->find($entity::class, $entity->getID()), $this->entitiesToRemove);
    }

    public function testTheIpnOfTheProjectIsShownOnTheProjectAndWhereItsPartsAreUsed(): void
    {
        $project = $this->createProject('IPN test project');
        $project->setIpn('68494651');
        $projectWithoutIpn = $this->createProject('Project without IPN');

        $part = new Part();
        $part->setName('IPN test part');
        $part->setCategory(
            $this->entityManager->getRepository(Category::class)->findOneBy([])
        );
        $this->entityManager->persist($part);
        $this->entitiesToRemove[] = $part;

        $entry = $this->createBOMEntry($project, '', 'Q1', 1.0, '');
        $entry->setPart($part);
        $this->entityManager->flush();

        $this->client->request('GET', sprintf('/en/project/%d/info', $project->getID()));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.card-header', '68494651');
        $this->assertSelectorTextContains('#project-info-ipn', '68494651');

        //The projects tab of the part lists the IPN of every project using it
        $crawler = $this->client->request('GET', sprintf('/en/part/%d/info', $part->getID()));
        $this->assertResponseIsSuccessful();
        $row = $crawler->filter('#projects table tbody tr')->first();
        $this->assertStringContainsString('IPN test project', $row->text());
        $this->assertStringContainsString('68494651', $row->text());

        //Without an IPN there is no empty IPN line
        $this->client->request('GET', sprintf('/en/project/%d/info', $projectWithoutIpn->getID()));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#project-info-ipn');
    }

    public function testProjectsAreFoundByTheirIpnAndNameInThePartSearch(): void
    {
        $project = $this->createProject('Searchable assembly');
        $project->setIpn('65469843');
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/en/parts/search?name=1&ipn=1&keyword=65469843');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#search-projects tbody tr'));
        $this->assertSelectorTextContains('#search-projects tbody tr', 'Searchable assembly');
        $this->assertSelectorTextContains('#search-projects tbody tr', '65469843');

        //Case-insensitive, by a part of the name
        $crawler = $this->client->request('GET', '/en/parts/search?name=1&keyword=SEARCHABLE');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#search-projects tbody tr'));

        //Only in the enabled fields
        $this->client->request('GET', '/en/parts/search?name=1&keyword=65469843');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#search-projects');
    }

    private function createProject(string $name): Project
    {
        $project = new Project();
        $project->setName($name);

        $this->entityManager->persist($project);
        $this->entitiesToRemove[] = $project;

        return $project;
    }

    private function createBOMEntry(
        Project $project,
        string $name,
        string $mountnames,
        float $quantity,
        string $comment,
    ): ProjectBOMEntry {
        $entry = new ProjectBOMEntry();
        $entry->setProject($project);
        $entry->setName($name);
        $entry->setMountnames($mountnames);
        $entry->setQuantity($quantity);
        $entry->setComment($comment);

        $this->entityManager->persist($entry);
        $this->entitiesToRemove[] = $entry;

        return $entry;
    }

    /**
     * Build the DataTables state sent by the browser.
     *
     * The table callback uses the configured server-side column definitions,
     * but order indexes refer to the complete ProjectBomEntriesDataTable.
     *
     * @param list<string> $exportColumns
     * @param list<string> $exportLabels
     *
     * @return array<string, mixed>
     */
    private function getDataTableRequest(
        array $exportColumns,
        array $exportLabels,
    ): array {
        return [
            '_dt' => 'dt',
            'draw' => 1,
            'start' => 0,
            'length' => 10,
            'columns' => [
                $this->getColumnRequest(
                    'picture',
                    false,
                    false
                ),
                $this->getColumnRequest(
                    'id',
                    true,
                    true
                ),
                $this->getColumnRequest(
                    'quantity',
                    true,
                    true
                ),
                $this->getColumnRequest(
                    'partId',
                    false,
                    true
                ),
                $this->getColumnRequest(
                    'name',
                    true,
                    true
                ),
                $this->getColumnRequest(
                    'ipn',
                    false,
                    true
                ),
                $this->getColumnRequest(
                    'description',
                    false,
                    false
                ),
                $this->getColumnRequest(
                    'category',
                    true,
                    true
                ),
                $this->getColumnRequest(
                    'footprint',
                    true,
                    true
                ),
                $this->getColumnRequest(
                    'manufacturer',
                    true,
                    true
                ),
                $this->getColumnRequest(
                    'manufacturing_status',
                    false,
                    true
                ),
                $this->getColumnRequest(
                    'mountnames',
                    true,
                    true
                ),
                $this->getColumnRequest(
                    'instockAmount',
                    false,
                    false
                ),
                $this->getColumnRequest(
                    'storelocation',
                    false,
                    true
                ),
                $this->getColumnRequest(
                    'price',
                    true,
                    true
                ),
                $this->getColumnRequest(
                    'ext_price',
                    false,
                    false
                ),
                $this->getColumnRequest(
                    'addedDate',
                    true,
                    true
                ),
                $this->getColumnRequest(
                    'lastModified',
                    true,
                    true
                ),
            ],
            'order' => [
                [
                    'column' => 4,
                    'dir' => 'asc',
                    'name' => '',
                ],
            ],
            'search' => [
                'value' => '',
                'regex' => false,
            ],
            'exportColumns' => $exportColumns,
            'exportLabels' => $exportLabels,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getColumnRequest(
        string $data,
        bool $searchable,
        bool $orderable,
    ): array {
        return [
            'data' => $data,
            'name' => '',
            'searchable' => $searchable,
            'orderable' => $orderable,
            'search' => [
                'value' => '',
                'regex' => false,
            ],
        ];
    }
}
