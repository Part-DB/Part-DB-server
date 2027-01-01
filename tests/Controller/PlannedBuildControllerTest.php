<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\PlannedBuildStatus;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Exceptions\ActiveReservationsException;
use App\Exceptions\PlanningStockConflictException;
use App\Helpers\Projects\PlannedProjectBuildRequest;
use App\Helpers\Projects\PlanProjectRequest;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Services\ProjectSystem\ProjectPlanningHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class PlannedBuildControllerTest extends WebTestCase
{
    use CsrfTokenTestTrait;

    private EntityManagerInterface $entityManager;

    private KernelBrowser $client;

    /**
     * @var list<object>
     */
    private array $entitiesToRemove = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();

        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $user = $this->entityManager->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $this->assertInstanceOf(User::class, $user, 'The admin fixture user was not found.');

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

    /**
     * Creates a project with one part BOM entry per given [part name, needed quantity, stock] entry. A stock of null
     * means the part has no stock lot at all.
     * @param  array<int, array{0: string, 1: float, 2: float|null}>  $parts
     */
    private function createProject(string $name, array $parts): Project
    {
        $category = $this->entityManager->find(Category::class, 1);
        $this->assertInstanceOf(Category::class, $category);

        $project = new Project();
        $project->setName($name);
        $this->entityManager->persist($project);
        $this->entitiesToRemove[] = $project;

        foreach ($parts as [$part_name, $quantity, $stock]) {
            $part = (new Part())->setName($part_name)->setCategory($category);
            if (null !== $stock) {
                $lot = new PartLot();
                $lot->setAmount($stock);
                $part->addPartLot($lot);
            }
            $this->entityManager->persist($part);
            $this->entitiesToRemove[] = $part;

            $entry = new ProjectBOMEntry();
            $entry->setPart($part);
            $entry->setQuantity($quantity);
            //The first request of a test runs against this very entity manager, so the project has to know its entries
            $project->addBomEntry($entry);
            $this->entityManager->persist($entry);
            $this->entitiesToRemove[] = $entry;
        }

        $this->entityManager->flush();

        return $project;
    }

    /**
     * Fetches the parts list of the given planned build like the datatable on its info page does, and returns the rows
     * (column name => rendered HTML). The column indices are the ones of a plan that is not cancelled.
     * @return list<array<string, mixed>>
     */
    private function fetchPartsTable(int $planned_build_id, string $order_column = 'name', string $direction = 'asc', string $search = ''): array
    {
        $column_indices = ['row_class' => 0, 'name' => 1, 'storage' => 2, 'needed' => 3, 'reserved' => 4, 'amount' => 5];

        $this->client->request('POST', sprintf('/en/planned_build/%d', $planned_build_id), [
            '_dt' => 'dt',
            'draw' => 1,
            'start' => 0,
            'length' => -1,
            'order' => [['column' => $column_indices[$order_column], 'dir' => $direction]],
            'search' => ['value' => $search, 'regex' => false],
        ]);
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];
    }

    /**
     * Returns the part names of the given rows of the parts list (see fetchPartsTable()), without the given prefix.
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private static function partNames(array $rows, string $prefix = ''): array
    {
        return array_map(static fn (array $row): string => str_replace($prefix, '', trim(strip_tags(explode('<br>', (string) $row['name'])[0]))), $rows);
    }

    /**
     * Plans the given project through the plan form (exactly like a user would), and returns the planned build.
     */
    private function planProject(Project $project, string $name): PlannedBuild
    {
        $crawler = $this->client->request('GET', sprintf('/en/project/%d/plan?n=1', $project->getID()));
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        $form = $crawler->filter('form[name="plan_project"]')->form();
        $form['plan_project[name]'] = $name;
        $this->client->submit($form);

        $this->assertTrue($this->client->getResponse()->isRedirect(), 'Planning should redirect to the new planned build');

        $planned_build = $this->entityManager->getRepository(PlannedBuild::class)->findOneBy(['name' => $name]);
        $this->assertInstanceOf(PlannedBuild::class, $planned_build);
        $this->entitiesToRemove[] = $planned_build;

        return $planned_build;
    }

    public function testIndexCanBeLoadedAndHandlesTheDataTableCallback(): void
    {
        $this->client->request('GET', '/en/planned_build');
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        //The DataTable JS posts back to the same URL, so it must not be restricted to GET
        $this->client->request('POST', '/en/planned_build');
        $this->assertTrue($this->client->getResponse()->isSuccessful());
    }

    public function testPartWithoutLotsIsListedOnThePlannedBuild(): void
    {
        $project = $this->createProject('Planned build list test', [
            ['PBCT part without lots', 2.0, null],
            ['PBCT part with stock', 1.0, 10.0],
        ]);

        $planned_build = $this->planProject($project, 'PBCT plan');
        $this->assertSame(PlannedBuildStatus::PLANNED, $planned_build->getStatus());
        //Only the part with stock got something reserved
        $this->assertCount(1, $planned_build->getReservations());

        //The part without any lot must be listed too, and the user is told why nothing is reserved for it
        $rows = array_combine(self::partNames($this->fetchPartsTable($planned_build->getID())), $this->fetchPartsTable($planned_build->getID()));
        $this->assertEqualsCanonicalizing(['PBCT part with stock', 'PBCT part without lots'], array_keys($rows));
        $this->assertStringContainsString('No stock lot yet', (string) $rows['PBCT part without lots']['storage']);
        //It can not be provided by the stock, so it is highlighted
        $this->assertSame('table-danger', $rows['PBCT part without lots']['$$rowClass']);
        $this->assertSame('', $rows['PBCT part with stock']['$$rowClass']);

        //It can not be built, as the part without lots has no stock
        $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build->getID()));
        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertStringContainsString('The following parts are still missing', (string) $this->client->getResponse()->getContent());
    }

    public function testPartsListOfThePlannedBuildCanBeSorted(): void
    {
        $project = $this->createProject('Planned build sort test', [
            ['PBST bravo', 5.0, 10.0],
            ['PBST alpha', 1.0, 20.0],
            ['PBST charlie', 3.0, null],
        ]);
        $planned_build = $this->planProject($project, 'PBST plan');

        $planned_build_id = $planned_build->getID();
        $positions = fn (string $column, string $direction): array => self::partNames($this->fetchPartsTable($planned_build_id, $column, $direction), 'PBST ');

        $this->assertSame(['alpha', 'bravo', 'charlie'], $positions('name', 'asc'));
        $this->assertSame(['charlie', 'bravo', 'alpha'], $positions('name', 'desc'));
        //Needed: alpha 1, charlie 3, bravo 5
        $this->assertSame(['alpha', 'charlie', 'bravo'], $positions('needed', 'asc'));
        $this->assertSame(['bravo', 'charlie', 'alpha'], $positions('needed', 'desc'));
        //Stock: charlie 0 (no lot), bravo 10, alpha 20
        $this->assertSame(['charlie', 'bravo', 'alpha'], $positions('amount', 'asc'));
    }

    public function testPartsListOfThePlannedBuildCanBeSearched(): void
    {
        $project = $this->createProject('Planned build search test', [
            ['PBSE resistor', 1.0, 10.0],
            ['PBSE capacitor', 1.0, 10.0],
        ]);
        $planned_build_id = $this->planProject($project, 'PBSE plan')->getID();

        $this->assertSame(['PBSE capacitor'], self::partNames($this->fetchPartsTable($planned_build_id, search: 'capac')));
        //Only the values are searched, not the rendered HTML (e.g. the link of the part)
        $this->assertSame([], self::partNames($this->fetchPartsTable($planned_build_id, search: 'href')));
    }

    public function testCancelledPlannedBuildsDoNotShowTheReservedColumn(): void
    {
        $project = $this->createProject('Planned build cancelled columns test', [
            ['PBCC part', 1.0, 10.0],
        ]);
        $planned_build_id = $this->planProject($project, 'PBCC plan')->getID();

        $this->assertArrayHasKey('reserved', $this->fetchPartsTable($planned_build_id)[0]);

        //Use the services of the current container (the client might have rebooted the kernel)
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertTrue(self::getContainer()->get(ProjectPlanningHelper::class)->cancelLocked($em->find(PlannedBuild::class, $planned_build_id)));

        //A cancelled plan neither reserves nor consumed anything
        $row = $this->fetchPartsTable($planned_build_id)[0];
        $this->assertArrayNotHasKey('reserved', $row);
        $this->assertArrayHasKey('amount', $row);
    }

    public function testBuildingAPlannedBuildKeepsItAsBuiltAndListsTheUsedParts(): void
    {
        $project = $this->createProject('Planned build build test', [
            ['PBBT part', 2.0, 10.0],
        ]);
        $planned_build = $this->planProject($project, 'PBBT plan');
        $planned_build_id = $planned_build->getID();

        $crawler = $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build_id));
        $form = $crawler->filter('form[name="planned_project_build"]')->form();
        $this->client->submit($form);
        $this->assertTrue($this->client->getResponse()->isRedirect());

        $this->entityManager->clear();
        $planned_build = $this->entityManager->find(PlannedBuild::class, $planned_build_id);
        $this->entitiesToRemove[] = $planned_build;

        //It is not deleted, but marked as built
        $this->assertInstanceOf(PlannedBuild::class, $planned_build);
        $this->assertSame(PlannedBuildStatus::BUILT, $planned_build->getStatus());
        $this->assertCount(0, $planned_build->getReservations());

        //The used parts are still listed (now as consumed)
        $this->assertSame(['PBBT part'], self::partNames($this->fetchPartsTable($planned_build_id)));

        //A built plan can not be built or cancelled again (e.g. by submitting a stale page)
        $this->client->request('POST', sprintf('/en/planned_build/%d/cancel', $planned_build_id), [
            '_token' => $this->createCsrfToken($this->client, 'cancel'.$planned_build_id),
        ]);
        $this->assertTrue($this->client->getResponse()->isRedirect());
        $this->entityManager->clear();
        $this->assertSame(PlannedBuildStatus::BUILT, $this->entityManager->find(PlannedBuild::class, $planned_build_id)->getStatus());
    }

    public function testPartWithActiveReservationsCanNotBeDeleted(): void
    {
        $project = $this->createProject('Planned build part delete test', [
            ['PBDT part', 1.0, 5.0],
        ]);
        $planned_build = $this->planProject($project, 'PBDT plan');

        $part = $this->entityManager->getRepository(Part::class)->findOneBy(['name' => 'PBDT part']);
        $this->assertInstanceOf(Part::class, $part);
        $this->assertTrue($part->hasReservations());
        $part_id = $part->getID();

        $crawler = $this->client->request('GET', sprintf('/en/part/%d/info', $part_id));
        $delete_form = $crawler->filter(sprintf('form[action$="/part/%d/delete"]', $part_id));
        $this->assertCount(1, $delete_form);
        $this->client->submit($delete_form->form());

        $this->assertTrue($this->client->getResponse()->isRedirect());
        $this->entityManager->clear();
        $this->assertNotNull($this->entityManager->find(Part::class, $part_id), 'The part must not have been deleted');
        $this->assertNotNull($this->entityManager->find(PlannedBuild::class, $planned_build->getID()));
    }

    public function testReservedStockCanNotBeWithdrawnManually(): void
    {
        $project = $this->createProject('Planned build withdraw test', [
            ['PBWT part', 3.0, 5.0],
        ]);
        $this->planProject($project, 'PBWT plan');

        $part = $this->entityManager->getRepository(Part::class)->findOneBy(['name' => 'PBWT part']);
        $lot = $part->getPartLots()->first();
        $lot_id = $lot->getID();
        //3 of the 5 are reserved by the planned build
        $this->assertEqualsWithDelta(2.0, $lot->getAvailableAmount(), PHP_FLOAT_EPSILON);

        $crawler = $this->client->request('GET', sprintf('/en/part/%d/info', $part->getID()));
        $token = $crawler->filter('input[name="_csfr"]')->first()->attr('value');

        $withdraw = function (float $amount) use ($part, $lot_id, $token): void {
            $this->client->request('POST', sprintf('/en/part/%d/add_withdraw', $part->getID()), [
                '_csfr' => $token,
                'lot_id' => $lot_id,
                'amount' => $amount,
                'action' => 'withdraw',
                'comment' => '',
            ]);
            $this->assertTrue($this->client->getResponse()->isRedirect());
            $this->entityManager->clear();
        };

        //More than what is available: refused with a message instead of an error, the stock stays untouched
        $withdraw(4.0);
        $this->assertEqualsWithDelta(5.0, $this->entityManager->find(PartLot::class, $lot_id)->getAmount(), PHP_FLOAT_EPSILON);

        //Exactly the available amount works
        $withdraw(2.0);
        $this->assertEqualsWithDelta(3.0, $this->entityManager->find(PartLot::class, $lot_id)->getAmount(), PHP_FLOAT_EPSILON);

        //The reserved stock is still there
        $this->assertEqualsWithDelta(3.0, $this->entityManager->find(PartLot::class, $lot_id)->getReservedAmount(), PHP_FLOAT_EPSILON);
    }

    public function testStocktakeOfAReservedLotKeepsTheReservation(): void
    {
        $project = $this->createProject('Planned build stocktake test', [
            ['PBST part', 3.0, 5.0],
        ]);
        $this->planProject($project, 'PBST plan');
        $part = $project->getBomEntries()->first()->getPart();
        $lot_id = $part->getPartLots()->first()->getID();

        $crawler = $this->client->request('GET', sprintf('/en/part/%d/info', $part->getID()));
        $token = $crawler->filter('#stocktake-modal input[name="_token"]')->attr('value');

        //The stocktake is done with the lot locked (like the other stock changes), and it can reduce the stock below
        //what is reserved
        $this->client->request('POST', sprintf('/en/part/%d/stocktake', $part->getID()), [
            '_token' => $token,
            'lot_id' => $lot_id,
            'actual_amount' => 2,
            'comment' => '',
        ]);
        $this->assertTrue($this->client->getResponse()->isRedirect());

        $connection = $this->entityManager->getConnection();
        $this->assertEqualsWithDelta(2.0, (float) $connection->fetchOne('SELECT amount FROM part_lots WHERE id = ?', [$lot_id]), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(3.0, (float) $connection->fetchOne('SELECT SUM(amount) FROM part_lot_reservations WHERE id_part_lot = ?', [$lot_id]), PHP_FLOAT_EPSILON);
    }

    public function testDeletingAProjectKeepsItsBuiltPlanWithoutProjectLink(): void
    {
        $project = $this->createProject('Planned build project delete test', [
            ['PBPD part', 1.0, 5.0],
        ]);
        $planned_build = $this->planProject($project, 'PBPD plan');
        $planned_build_id = $planned_build->getID();
        $project_id = $project->getID();

        $crawler = $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build_id));
        $this->client->submit($crawler->filter('form[name="planned_project_build"]')->form());
        $this->assertTrue($this->client->getResponse()->isRedirect());

        $this->entityManager->clear();
        $planned_build = $this->entityManager->find(PlannedBuild::class, $planned_build_id);
        $this->entitiesToRemove[] = $planned_build;
        $this->assertSame(PlannedBuildStatus::BUILT, $planned_build->getStatus());
        $this->assertSame($project_id, $planned_build->getProject()?->getID());

        //Delete the project: SQLite does not enforce "ON DELETE SET NULL", so the link has to be cleared by the ORM
        $this->entityManager->remove($this->entityManager->find(Project::class, $project_id));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $planned_build = $this->entityManager->find(PlannedBuild::class, $planned_build_id);
        $this->entitiesToRemove[] = $planned_build;
        $this->assertNull($planned_build->getProject());

        //The history of the plan can still be opened
        $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build_id));
        $this->assertTrue($this->client->getResponse()->isSuccessful());
    }

    public function testPlanIsRejectedIfStockWasReservedConcurrently(): void
    {
        $project = $this->createProject('Planned build conflict test', [
            ['PBCT part', 3.0, 5.0],
        ]);
        $bom_entry = $project->getBomEntries()->first();
        $lot = $bom_entry->getPart()->getPartLots()->first();

        //The request is created while all 5 pieces still look available
        $request = new PlanProjectRequest($project, 1);
        $request->setName('PBCT plan');
        $this->assertEqualsWithDelta(3.0, $request->getLotReservationAmount($lot), PHP_FLOAT_EPSILON);

        //Meanwhile another request reserves 4 of them. The in-memory lot does not know about it (stale state).
        $other = new PlannedBuild();
        $other->setName('PBCT other plan');
        $other->setProject($project);
        $reservation = new PartLotReservation($other, $bom_entry, $lot, 4.0);
        $this->entityManager->persist($other);
        $this->entityManager->persist($reservation);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $other;
        $this->entitiesToRemove[] = $reservation;
        $this->assertEqualsWithDelta(5.0, $lot->getAvailableAmount(), PHP_FLOAT_EPSILON);

        $helper = self::getContainer()->get(ProjectPlanningHelper::class);
        try {
            $helper->createAndSavePlan($request);
            $this->fail('The plan must be rejected, as only 1 piece is still available');
        } catch (PlanningStockConflictException) {
            //expected
        }

        $this->assertNull($this->entityManager->getRepository(PlannedBuild::class)->findOneBy(['name' => 'PBCT plan']));
        //The lot was reloaded while checking, so it knows the real amount now
        $this->assertEqualsWithDelta(5.0, $lot->getAmount(), PHP_FLOAT_EPSILON);

        //Clean up the in-memory associations, so that the test data can be removed again
        $lot->removeReservation($reservation);
        $bom_entry->removeReservation($reservation);
        $other->removeReservation($reservation);
    }

    public function testPlanIsRejectedIfTheBOMOrALotWasChangedConcurrently(): void
    {
        $project = $this->createProject('Planned build BOM change test', [
            ['PBBC part', 1.0, 5.0],
            ['PBBC other part', 1.0, 5.0],
        ]);
        [$entry, $other_entry] = $project->getBomEntries()->toArray();
        $lot = $entry->getPart()->getPartLots()->first();
        $other_part_id = $other_entry->getPart()->getID();
        $helper = self::getContainer()->get(ProjectPlanningHelper::class);
        $connection = $this->entityManager->getConnection();

        $changes = [
            //Another request changes the part of a BOM entry: the reservations would not belong to the entry's part anymore
            'part of a BOM entry' => [
                'UPDATE project_bom_entries SET id_part = ? WHERE id = ?', [$other_part_id, $entry->getID()],
                'UPDATE project_bom_entries SET id_part = ? WHERE id = ?', [$entry->getPart()->getID(), $entry->getID()],
            ],
            //Or the quantity of a BOM entry is reduced, so the amounts to reserve would be too high
            'quantity of a BOM entry' => [
                'UPDATE project_bom_entries SET quantity = ? WHERE id = ?', [0.5, $entry->getID()],
                'UPDATE project_bom_entries SET quantity = ? WHERE id = ?', [$entry->getQuantity(), $entry->getID()],
            ],
            //Or the lot expired in the meantime, so its stock can not be used for the build anymore
            'expired lot' => [
                'UPDATE part_lots SET expiration_date = ? WHERE id = ?', ['2000-01-01 00:00:00', $lot->getID()],
                'UPDATE part_lots SET expiration_date = NULL WHERE id = ?', [$lot->getID()],
            ],
        ];

        foreach ($changes as $change => [$sql, $params, $undo_sql, $undo_params]) {
            $request = new PlanProjectRequest($project, 1);
            $request->setName('PBBC plan');
            $connection->executeStatement($sql, $params);
            try {
                $helper->createAndSavePlan($request);
                $this->fail(sprintf('The plan must be rejected after a concurrent change of the %s', $change));
            } catch (PlanningStockConflictException) {
                //expected
            } finally {
                $connection->executeStatement($undo_sql, $undo_params);
                $this->entityManager->refresh($entry);
                $this->entityManager->refresh($lot);
            }
            $this->assertNull($this->entityManager->getRepository(PlannedBuild::class)->findOneBy(['name' => 'PBBC plan']));
        }

        //A BOM entry that was added in the meantime is not part of the (validated) request, so it is not reloaded and
        //nothing is reserved for it
        $new_part = (new Part())->setName('PBBC new part')->setCategory($entry->getPart()->getCategory());
        $new_part->addPartLot((new PartLot())->setAmount(5.0));
        $this->entityManager->persist($new_part);
        $this->entityManager->flush();
        array_unshift($this->entitiesToRemove, $new_part);
        $request = new PlanProjectRequest($project, 1);
        $request->setName('PBBC plan');
        $connection->executeStatement("INSERT INTO project_bom_entries (id_device, id_part, quantity, mountnames, comment) VALUES (?, ?, 1, '', '')",
            [$project->getID(), $new_part->getID()]);
        try {
            $plan = $helper->createAndSavePlan($request);
            $this->entitiesToRemove[] = $plan;
            $this->assertCount(2, $plan->getReservations());
            $this->assertCount(2, $project->getBomEntries());
        } finally {
            $connection->executeStatement('DELETE FROM project_bom_entries WHERE id_part = ?', [$new_part->getID()]);
        }
    }

    public function testDeletingAnActivePlanRequiresThePermissionToReleaseStock(): void
    {
        $project = $this->createProject('Planned build delete permission test', [
            ['PBDP part', 1.0, 5.0],
        ]);
        $planned_build = $this->planProject($project, 'PBDP plan');
        $planned_build_id = $planned_build->getID();

        //A user that may delete planned builds, but is not allowed to release stock
        $user = new User();
        $user->setName('pbdp_user');
        $user->setPassword('not-used');
        $user->setNeedPwChange(false);
        $user->getPermissions()
            ->setPermissionValue('planned_builds', 'read', true)
            ->setPermissionValue('planned_builds', 'delete', true)
            ->setPermissionValue('parts_stock', 'release', false);
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $user;

        $this->client->loginUser($user);
        $token = $this->createCsrfToken($this->client, 'delete_planned_build'.$planned_build_id);

        $this->expectException(AccessDeniedException::class);
        try {
            $this->client->request('DELETE', sprintf('/en/planned_build/%d', $planned_build_id), ['_token' => $token]);
        } finally {
            $this->entityManager->clear();
            //The plan is still active and its reservations are intact
            $plan = $this->entityManager->find(PlannedBuild::class, $planned_build_id);
            $this->assertSame(PlannedBuildStatus::PLANNED, $plan->getStatus());
            $this->assertCount(1, $plan->getReservations());
        }
    }

    public function testBuildingReloadsTheStatusOfThePlan(): void
    {
        $project = $this->createProject('Planned build twice test', [
            ['PBTT part', 2.0, 10.0],
        ]);
        $planned_build = $this->planProject($project, 'PBTT plan');
        $planned_build_id = $planned_build->getID();

        //Use the services of the current container (the client might have rebooted the kernel)
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $helper = self::getContainer()->get(ProjectPlanningHelper::class);
        $plan = $em->find(PlannedBuild::class, $planned_build_id);
        $this->assertSame(PlannedBuildStatus::PLANNED, $plan->getStatus());

        //Another request builds the plan in the meantime. The already loaded plan does not know about it (stale state).
        $connection = $em->getConnection();
        $connection->executeStatement(
            'UPDATE planned_builds SET status = ? WHERE id = ?', [PlannedBuildStatus::BUILT->value, $planned_build_id]
        );
        $this->assertSame(PlannedBuildStatus::PLANNED, $plan->getStatus());

        //Building it locks and reloads it first, so it is not built a second time
        $error = $helper->buildAndSave(new PlannedProjectBuildRequest($plan), static fn (PartLot $lot): bool => true,
            static function (): void {});
        $this->assertSame('planned_build.flash.not_planned', $error);
        $this->assertSame(PlannedBuildStatus::BUILT, $plan->getStatus());
        //Nothing was withdrawn
        $this->assertEqualsWithDelta(10.0, (float) $connection->fetchOne('SELECT amount FROM part_lots WHERE id = ?',
            [$project->getBomEntries()->first()->getPart()->getPartLots()->first()->getID()]), PHP_FLOAT_EPSILON);

        //Back to planned, so that the test data can be removed again
        $connection->executeStatement(
            'UPDATE planned_builds SET status = ? WHERE id = ?', [PlannedBuildStatus::PLANNED->value, $planned_build_id]
        );
    }

    public function testWithdrawingIsRejectedIfStockWasReservedConcurrently(): void
    {
        $project = $this->createProject('Planned build withdraw race test', [
            ['PBWR part', 3.0, 5.0],
        ]);
        $bom_entry = $project->getBomEntries()->first();
        $lot = $bom_entry->getPart()->getPartLots()->first();

        //Another request reserves 4 of the 5 pieces. The in-memory lot does not know about it (stale state).
        $other = new PlannedBuild();
        $other->setName('PBWR other plan');
        $other->setProject($project);
        $reservation = new PartLotReservation($other, $bom_entry, $lot, 4.0);
        $this->entityManager->persist($other);
        $this->entityManager->persist($reservation);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $other;
        $this->entitiesToRemove[] = $reservation;
        $this->assertEqualsWithDelta(5.0, $lot->getAvailableAmount(), PHP_FLOAT_EPSILON);

        $helper = self::getContainer()->get(PartLotWithdrawAddHelper::class);
        try {
            $helper->withLockedLots([$lot], static fn () => $helper->withdraw($lot, 4.0, 'race'));
            $this->fail('The withdrawal must be rejected, as only 1 piece is still available');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Not enough stock', $e->getMessage());
        }

        //The lot was reloaded while locking it, so it knows the reservation now, and nothing was withdrawn
        $this->assertEqualsWithDelta(4.0, $lot->getReservedAmount(), PHP_FLOAT_EPSILON);
        $this->entityManager->clear();
        $this->assertEqualsWithDelta(5.0, $this->entityManager->find(PartLot::class, $lot->getID())->getAmount(), PHP_FLOAT_EPSILON);

        //Remove the test data via SQL, as the entity manager was cleared
        $this->entityManager->getConnection()->executeStatement('DELETE FROM part_lot_reservations WHERE id = ?', [$reservation->getID()]);
        $this->entityManager->getConnection()->executeStatement('DELETE FROM planned_builds WHERE id = ?', [$other->getID()]);
        $this->entitiesToRemove = [];
    }

    public function testRecursiveProjectDeletionChecksSubProjects(): void
    {
        $parent = new Project();
        $parent->setName('PBRD parent');
        $this->entityManager->persist($parent);
        $this->entitiesToRemove[] = $parent;

        $child = $this->createProject('PBRD child', [
            ['PBRD part', 1.0, 5.0],
        ]);
        $child->setParent($parent);
        $this->entityManager->flush();
        $this->planProject($child, 'PBRD plan');

        //The parent has no active plan itself, but its sub-project has
        $crawler = $this->client->request('GET', sprintf('/en/project/%d/edit', $parent->getID()));
        $token = $crawler->filter(sprintf('form[action$="/project/%d"] input[name="_token"]', $parent->getID()))->attr('value');
        $this->client->request('DELETE', sprintf('/en/project/%d', $parent->getID()), [
            '_token' => $token,
            'delete_recursive' => '1',
        ]);
        $this->assertTrue($this->client->getResponse()->isRedirect());

        $this->entityManager->clear();
        $this->assertNotNull($this->entityManager->find(Project::class, $parent->getID()), 'The parent must not have been deleted');
        $this->assertNotNull($this->entityManager->find(Project::class, $child->getID()), 'The child must not have been deleted');
        $this->entitiesToRemove = [];
    }

    public function testLockingLotsReloadsReservationsMadeInTheMeantime(): void
    {
        $project = $this->createProject('Planned build lock reload test', [
            ['PBLR part', 3.0, 5.0],
        ]);
        $bom_entry = $project->getBomEntries()->first();
        $lot = $bom_entry->getPart()->getPartLots()->first();
        $this->assertEqualsWithDelta(5.0, $lot->getAvailableAmount(), PHP_FLOAT_EPSILON);

        //Another request reserves 4 pieces. The loaded lot does not know about it (stale state).
        $other = new PlannedBuild();
        $other->setName('PBLR other plan');
        $other->setProject($project);
        $reservation = new PartLotReservation($other, $bom_entry, $lot, 4.0);
        $this->entityManager->persist($other);
        $this->entityManager->persist($reservation);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $other;
        $this->entitiesToRemove[] = $reservation;
        $this->assertEqualsWithDelta(5.0, $lot->getAvailableAmount(), PHP_FLOAT_EPSILON);

        $helper = self::getContainer()->get(PartLotWithdrawAddHelper::class);
        $available = $helper->withLockedLots([$lot], static fn (): float => $lot->getAvailableAmount());

        //Locking the lot reloads it, so the withdrawal checks the real availability
        $this->assertEqualsWithDelta(1.0, $available, PHP_FLOAT_EPSILON);

        //Clean up the in-memory associations, so that the test data can be removed again
        $lot->removeReservation($reservation);
        $bom_entry->removeReservation($reservation);
        $other->removeReservation($reservation);
    }

    public function testCancellingAPlanThatWasBuiltInTheMeantimeIsRefused(): void
    {
        //Get the service before the first request: the client reboots the kernel for every request
        $helper = self::getContainer()->get(ProjectPlanningHelper::class);

        $project = $this->createProject('Planned build cancel race test', [
            ['PBCR part', 1.0, 5.0],
        ]);
        $planned_build = $this->planProject($project, 'PBCR plan');
        $planned_build_id = $planned_build->getID();
        $this->assertSame(PlannedBuildStatus::PLANNED, $planned_build->getStatus());

        //Another request builds the plan: the loaded plan is outdated now
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE planned_builds SET status = ? WHERE id = ?',
            [PlannedBuildStatus::BUILT->value, $planned_build_id]
        );
        $this->assertSame(PlannedBuildStatus::PLANNED, $planned_build->getStatus());

        $this->assertFalse($helper->cancelLocked($planned_build));

        $this->entityManager->clear();
        $this->assertSame(PlannedBuildStatus::BUILT, $this->entityManager->find(PlannedBuild::class, $planned_build_id)->getStatus());
    }

    /**
     * Discards the unsaved (refused) changes of the given entity manager, and reloads the test data that has to be
     * removed again from the entity manager of the test.
     */
    private function discardRefusedChanges(EntityManagerInterface $em): void
    {
        $em->clear();
        $this->entitiesToRemove = array_values(array_filter(array_map(
            fn (object $entity): ?object => $this->entityManager->find($entity::class, $entity->getID()),
            $this->entitiesToRemove
        )));
    }

    public function testBuildAndSaveRefusesAPlanThatWasBuiltInTheMeantime(): void
    {
        $project = $this->createProject('Planned build buildAndSave built test', [
            ['PBBS part', 2.0, 10.0],
        ]);
        $planned_build_id = $this->planProject($project, 'PBBS plan')->getID();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $helper = self::getContainer()->get(ProjectPlanningHelper::class);
        $plan = $em->find(PlannedBuild::class, $planned_build_id);
        $lot_id = $plan->getReservations()->first()->getPartLot()->getID();

        //Another request builds the plan in the meantime. The already loaded plan does not know about it (stale state).
        $em->getConnection()->executeStatement(
            'UPDATE planned_builds SET status = ? WHERE id = ?', [PlannedBuildStatus::BUILT->value, $planned_build_id]
        );

        $error = $helper->buildAndSave(new PlannedProjectBuildRequest($plan), static fn (PartLot $lot): bool => true,
            static function (): void {});

        //It is not built a second time
        $this->assertSame('planned_build.flash.not_planned', $error);
        $this->discardRefusedChanges($em);
        $this->assertEqualsWithDelta(10.0, $this->entityManager->find(PartLot::class, $lot_id)->getAmount(), PHP_FLOAT_EPSILON);

        //Back to planned, so that the test data can be removed again
        $em->getConnection()->executeStatement(
            'UPDATE planned_builds SET status = ? WHERE id = ?', [PlannedBuildStatus::PLANNED->value, $planned_build_id]
        );
    }

    public function testBuildAndSaveRefusesIfTheStockIsNotEnoughAnymore(): void
    {
        $project = $this->createProject('Planned build buildAndSave stock test', [
            ['PBBN part', 2.0, 10.0],
        ]);
        $planned_build_id = $this->planProject($project, 'PBBN plan')->getID();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $helper = self::getContainer()->get(ProjectPlanningHelper::class);
        $plan = $em->find(PlannedBuild::class, $planned_build_id);
        $lot_id = $plan->getReservations()->first()->getPartLot()->getID();

        //A stocktake reduces the stock below what the plan needs in the meantime
        $em->getConnection()->executeStatement('UPDATE part_lots SET amount = ? WHERE id = ?', [1.0, $lot_id]);

        $error = $helper->buildAndSave(new PlannedProjectBuildRequest($plan), static fn (PartLot $lot): bool => true,
            static function (): void {});

        //Refused, and nothing was saved
        $this->assertSame('planned_build.build.flash.not_fully_reserved', $error);
        $this->discardRefusedChanges($em);
        $this->assertSame(PlannedBuildStatus::PLANNED, $this->entityManager->find(PlannedBuild::class, $planned_build_id)->getStatus());
        $this->assertEqualsWithDelta(1.0, $this->entityManager->find(PartLot::class, $lot_id)->getAmount(), PHP_FLOAT_EPSILON);
    }

    public function testBuildAndSaveRollsBackIfTheUserMayNotBuild(): void
    {
        $project = $this->createProject('Planned build buildAndSave authorize test', [
            ['PBBA part', 2.0, 10.0],
        ]);
        $planned_build_id = $this->planProject($project, 'PBBA plan')->getID();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $helper = self::getContainer()->get(ProjectPlanningHelper::class);
        $plan = $em->find(PlannedBuild::class, $planned_build_id);
        $lot_id = $plan->getReservations()->first()->getPartLot()->getID();

        try {
            $helper->buildAndSave(new PlannedProjectBuildRequest($plan), static fn (PartLot $lot): bool => true,
                static function (): void {
                    throw new AccessDeniedException();
                });
            $this->fail('The access denied exception should have been rethrown');
        } catch (AccessDeniedException) {
            //Expected
        }

        $this->discardRefusedChanges($em);
        $this->assertSame(PlannedBuildStatus::PLANNED, $this->entityManager->find(PlannedBuild::class, $planned_build_id)->getStatus());
        $this->assertEqualsWithDelta(10.0, $this->entityManager->find(PartLot::class, $lot_id)->getAmount(), PHP_FLOAT_EPSILON);
    }

    /**
     * Gives the given project a builds part, with a single lot of the given amount (or no lot at all, if null).
     */
    private function addBuildPart(Project $project, string $name, ?float $lot_amount): Part
    {
        $category = $this->entityManager->find(Category::class, 1);
        $this->assertInstanceOf(Category::class, $category);

        $build_part = (new Part())->setName($name)->setCategory($category);
        if (null !== $lot_amount) {
            $lot = new PartLot();
            $lot->setAmount($lot_amount);
            $build_part->addPartLot($lot);
        }
        $this->entityManager->persist($build_part);
        $project->setBuildPart($build_part);
        $this->entityManager->flush();
        //Removed last, after the project that references it
        array_unshift($this->entitiesToRemove, $build_part);

        return $build_part;
    }

    public function testBuildingReloadsTheLotTheBuildsAreAddedTo(): void
    {
        $project = $this->createProject('Planned build builds lot lock test', [
            ['PBBL part', 1.0, 5.0],
        ]);
        $build_part = $this->addBuildPart($project, 'PBBL builds part', 5.0);
        $builds_lot_id = $build_part->getPartLots()->first()->getID();
        $planned_build = $this->planProject($project, 'PBBL plan');
        $planned_build_id = $planned_build->getID();

        //Use the services of the current container (the client might have rebooted the kernel)
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $helper = self::getContainer()->get(ProjectPlanningHelper::class);
        $build_request = new PlannedProjectBuildRequest($em->find(PlannedBuild::class, $planned_build_id));
        $builds_lot = $build_request->getBuildsPartLot();
        $this->assertInstanceOf(PartLot::class, $builds_lot);
        $this->assertSame($builds_lot_id, $builds_lot->getID());
        $this->assertEqualsWithDelta(5.0, $builds_lot->getAmount(), PHP_FLOAT_EPSILON);

        //Another build adds its builds to the same lot in the meantime. The loaded lot does not know about it.
        $connection = $em->getConnection();
        $connection->executeStatement('UPDATE part_lots SET amount = ? WHERE id = ?', [8.0, $builds_lot_id]);
        $this->assertEqualsWithDelta(5.0, $builds_lot->getAmount(), PHP_FLOAT_EPSILON);

        //Building locks and reloads the lot first, so the builds are added to the current amount (and nothing gets lost)
        $error = $helper->buildAndSave($build_request, static fn (PartLot $lot): bool => true, static function (): void {});
        $this->assertNull($error);
        $this->assertEqualsWithDelta(9.0, (float) $connection->fetchOne('SELECT amount FROM part_lots WHERE id = ?', [$builds_lot_id]),
            PHP_FLOAT_EPSILON);
    }

    /**
     * Creates (and logs in) a user with the given permissions. Reading planned builds also needs the permissions to read
     * projects and parts, which are always given.
     * @param  array<string, array<string, bool>>  $permissions
     */
    private function loginUserWithPermissions(string $name, array $permissions): User
    {
        $user = new User();
        $user->setName($name);
        $user->setPassword('not-used');
        $user->setNeedPwChange(false);
        $user->getPermissions()
            ->setPermissionValue('projects', 'read', true)
            ->setPermissionValue('parts', 'read', true);
        foreach ($permissions as $permission => $operations) {
            foreach ($operations as $operation => $value) {
                $user->getPermissions()->setPermissionValue($permission, $operation, $value);
            }
        }
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $user;

        $this->client->loginUser($user);

        return $user;
    }

    public function testUsersWhoMayNotAddStockBuildWithoutAddingTheBuilds(): void
    {
        $project = $this->createProject('Planned build new builds lot test', [
            ['PBNL part', 1.0, 5.0],
        ]);
        //Without a lot, the builds would be added to a new lot by default
        $build_part = $this->addBuildPart($project, 'PBNL builds part', null);
        $build_part_id = $build_part->getID();
        $planned_build = $this->planProject($project, 'PBNL plan');
        $planned_build_id = $planned_build->getID();

        //A user that may build the plan and edit parts, but may not add stock
        $this->loginUserWithPermissions('pbnl_user', [
            'planned_builds' => ['read' => true, 'edit' => true],
            'parts' => ['edit' => true],
            'parts_stock' => ['withdraw' => true, 'add' => false],
        ]);

        $crawler = $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build_id));
        $form = $crawler->filter('form[name="planned_project_build"]')->form();
        //Adding the builds is not offered to them
        $this->assertNotNull($crawler->filter('#planned_project_build_addBuildsToBuildsPart')->attr('disabled'));
        $this->assertNull($crawler->filter('#planned_project_build_addBuildsToBuildsPart')->attr('checked'));

        //Even if they try anyway, the builds are not added (the disabled field is ignored)
        $values = $form->getPhpValues();
        $values['planned_project_build']['addBuildsToBuildsPart'] = '1';
        $this->client->request('POST', $form->getUri(), $values);
        $this->assertTrue($this->client->getResponse()->isRedirect());

        //The plan was built, but no lot was created
        $this->entityManager->clear();
        $this->assertSame(PlannedBuildStatus::BUILT, $this->entityManager->find(PlannedBuild::class, $planned_build_id)->getStatus());
        $this->assertCount(0, $this->entityManager->find(Part::class, $build_part_id)->getPartLots());
    }

    public function testPlannedBuildsCanOnlyBeViewedWithThePermissionToReadProjectsAndParts(): void
    {
        $project = $this->createProject('Planned build read permission test', [
            ['PBRP part', 1.0, 5.0],
        ]);
        $planned_build = $this->planProject($project, 'PBRP plan');

        //A user that may read planned builds, but not the projects (and parts) they show
        $user = new User();
        $user->setName('pbrp_user');
        $user->setPassword('not-used');
        $user->setNeedPwChange(false);
        $user->getPermissions()
            ->setPermissionValue('planned_builds', 'read', true)
            ->setPermissionValue('projects', 'read', false)
            ->setPermissionValue('parts', 'read', true);
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $user;
        $this->client->loginUser($user);

        $this->expectException(AccessDeniedException::class);
        $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build->getID()));
    }

    public function testReadOnlyUsersAreNotOfferedTheActionsOfAPlannedBuild(): void
    {
        $project = $this->createProject('Planned build read only test', [
            ['PBRO part', 1.0, 5.0],
        ]);
        $planned_build = $this->planProject($project, 'PBRO plan');

        $this->loginUserWithPermissions('pbro_user', [
            'planned_builds' => ['read' => true],
        ]);
        $crawler = $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build->getID()));
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        //No build form (it would list the lots of the builds part), and the actions are disabled
        $this->assertCount(0, $crawler->filter('form[name="planned_project_build"]'));
        $this->assertNotNull($crawler->filter('button[data-bs-target="#planned-project-build-modal"]')->attr('disabled'));
        $this->assertNotNull($crawler->filter('button[data-bs-target="#planned-project-cancel-modal"]')->attr('disabled'));
        //The plan can be built (by someone who may), so no warning about missing parts is shown
        $this->assertCount(0, $crawler->filter('.alert-warning'));
    }

    public function testBuildsCanNotBeAddedToALotWithUnknownStock(): void
    {
        $project = $this->createProject('Planned build unknown builds lot test', [
            ['PBUL part', 1.0, 5.0],
        ]);
        $build_part = $this->addBuildPart($project, 'PBUL builds part', 0.0);
        $builds_lot = $build_part->getPartLots()->first();
        $builds_lot->setInstockUnknown(true);
        $this->entityManager->flush();
        $planned_build = $this->planProject($project, 'PBUL plan');
        $planned_build_id = $planned_build->getID();

        $crawler = $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build_id));
        $form = $crawler->filter('form[name="planned_project_build"]')->form();
        $form['planned_project_build[buildsPartLot]']->select((string) $builds_lot->getID());
        $this->client->submit($form);
        $this->assertTrue($this->client->getResponse()->isRedirect());

        //The user is told why, and nothing was built
        $this->client->followRedirect();
        $this->assertStringContainsString(
            self::getContainer()->get('translator')->trans('planned_build.build.flash.builds_lot_not_addable'),
            $this->client->getResponse()->getContent()
        );
        $this->entityManager->clear();
        $this->assertSame(PlannedBuildStatus::PLANNED, $this->entityManager->find(PlannedBuild::class, $planned_build_id)->getStatus());
        $this->entitiesToRemove = [
            $this->entityManager->find(Part::class, $build_part->getID()),
            ...array_map(fn (object $entity): ?object => $this->entityManager->find($entity::class, $entity->getID()), $this->entitiesToRemove),
        ];
    }

    public function testMissingPartsCountUnreservedStockOnlyOnce(): void
    {
        //Plan A needs 10 pieces, but only 5 of them are reserved for it, as the other 5 were added to the lot afterward
        $project_a = $this->createProject('Planned build missing parts test A', [
            ['PBMP part', 10.0, 10.0],
        ]);
        $entry_a = $project_a->getBomEntries()->first();
        $part = $entry_a->getPart();
        $lot = $part->getPartLots()->first();

        //Plan B needs the same part, but has nothing reserved
        $project_b = new Project();
        $project_b->setName('Planned build missing parts test B');
        $entry_b = new ProjectBOMEntry();
        $entry_b->setPart($part);
        $entry_b->setQuantity(5.0);
        $project_b->addBomEntry($entry_b);
        $this->entityManager->persist($project_b);
        $this->entitiesToRemove[] = $project_b;

        $plan_a = new PlannedBuild();
        $plan_a->setName('PBMP plan A');
        $plan_a->setProject($project_a);
        $reservation = new PartLotReservation($plan_a, $entry_a, $lot, 5.0);
        $plan_a->addReservation($reservation);
        $entry_a->addReservation($reservation);
        $lot->addReservation($reservation);
        $this->entityManager->persist($plan_a);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $plan_a;

        $plan_b = new PlannedBuild();
        $plan_b->setName('PBMP plan B');
        $plan_b->setProject($project_b);
        $this->entityManager->persist($plan_b);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $plan_b;

        //The 5 unreserved pieces can only be used by one of them: the plan that was created first
        $this->assertSame(['PBMP plan B'], $this->getPlansWithMissingParts([$plan_a, $plan_b]));
    }

    public function testDeletingIsRefusedIfStockWasReservedInTheMeantime(): void
    {
        $project = $this->createProject('Planned build delete race test', [
            ['PBDR part', 1.0, 5.0],
        ]);
        $bom_entry = $project->getBomEntries()->first();
        $lot = $bom_entry->getPart()->getPartLots()->first();

        //Another request reserves stock. The loaded lot and BOM entry do not know about it (stale state).
        $other = new PlannedBuild();
        $other->setName('PBDR other plan');
        $other->setProject($project);
        $reservation = new PartLotReservation($other, $bom_entry, $lot, 1.0);
        $this->entityManager->persist($other);
        $this->entityManager->persist($reservation);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $other;
        $this->entitiesToRemove[] = $reservation;
        $this->assertTrue($lot->getReservations()->isEmpty());

        foreach ([$lot, $bom_entry] as $element) {
            try {
                $this->entityManager->remove($element);
                $this->fail('Removing an element with reservations must be refused');
            } catch (ActiveReservationsException) {
                //Expected
            }
        }
    }

    public function testThePartOrProjectOfReservedStockCanNotBeChanged(): void
    {
        $project = $this->createProject('Planned build change validation test', [
            ['PBCV part', 1.0, 5.0],
        ]);
        $bom_entry = $project->getBomEntries()->first();
        $part = $bom_entry->getPart();
        $lot = $part->getPartLots()->first();

        $plan = new PlannedBuild();
        $plan->setName('PBCV plan');
        $plan->setProject($project);
        $reservation = new PartLotReservation($plan, $bom_entry, $lot, 1.0);
        $plan->addReservation($reservation);
        $bom_entry->addReservation($reservation);
        $lot->addReservation($reservation);
        $this->entityManager->persist($plan);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $plan;

        $validator = self::getContainer()->get(ValidatorInterface::class);
        $templates = static fn (iterable $violations): array => array_map(
            static fn ($violation): string => $violation->getMessageTemplate(), iterator_to_array($violations)
        );
        $this->assertNotContains('validator.part_lot.part_has_reservations', $templates($validator->validate($lot)));
        $this->assertNotContains('project.bom_entry.part_has_reservations', $templates($validator->validate($bom_entry)));

        $other_part = (new Part())->setName('PBCV other part')->setCategory($part->getCategory());
        try {
            $lot->setPart($other_part);
            $this->assertContains('validator.part_lot.part_has_reservations', $templates($validator->validate($lot)));
        } finally {
            $lot->setPart($part);
        }

        try {
            $bom_entry->setPart($other_part);
            $this->assertContains('project.bom_entry.part_has_reservations', $templates($validator->validate($bom_entry)));
        } finally {
            $bom_entry->setPart($part);
        }

        try {
            $bom_entry->setProject(new Project());
            $this->assertContains('project.bom_entry.project_has_reservations', $templates($validator->validate($bom_entry)));
        } finally {
            $bom_entry->setProject($project);
        }
    }

    public function testDeletingAProjectWhoseBuildsPartIsReservedIsRefused(): void
    {
        $module = $this->createProject('PBBP module', [
            ['PBBP module part', 1.0, 5.0],
        ]);
        $builds_part = $this->addBuildPart($module, 'PBBP builds part', 5.0);

        //Another project uses the builds of the first one, and its plan reserves them
        $device = new Project();
        $device->setName('PBBP device');
        $this->entityManager->persist($device);
        $this->entitiesToRemove[] = $device;
        $entry = new ProjectBOMEntry();
        $entry->setPart($builds_part);
        $entry->setQuantity(1.0);
        $device->addBomEntry($entry);
        $this->entityManager->persist($entry);
        $this->entitiesToRemove[] = $entry;
        $this->entityManager->flush();
        $plan = $this->planProject($device, 'PBBP plan');
        $this->assertCount(1, $plan->getReservations());

        $crawler = $this->client->request('GET', sprintf('/en/project/%d/edit', $module->getID()));
        $token = $crawler->filter(sprintf('form[action$="/project/%d"] input[name="_token"]', $module->getID()))->attr('value');
        //Like the real form, so that the redirect is followed with a GET request
        $this->client->request('POST', sprintf('/en/project/%d', $module->getID()), ['_method' => 'DELETE', '_token' => $token]);
        $this->assertTrue($this->client->getResponse()->isRedirect());

        //Not deleted (with the builds part), and the user is told why
        $this->client->followRedirect();
        $this->assertStringContainsString(
            self::getContainer()->get('translator')->trans('project.delete.blocked_by_build_part_reservations'),
            $this->client->getResponse()->getContent()
        );
        $this->assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM projects WHERE id = ?', [$module->getID()]));
        $this->assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM parts WHERE id = ?', [$builds_part->getID()]));
    }

    public function testPlannedBuildsTableKeepsTheChosenOrder(): void
    {
        //Created in an order that is neither ascending nor descending by name
        foreach (['PBTO b', 'PBTO c', 'PBTO a'] as $name) {
            $plan = new PlannedBuild();
            $plan->setName($name);
            $plan->setStatus(PlannedBuildStatus::CANCELLED);
            $this->entityManager->persist($plan);
            $this->entitiesToRemove[] = $plan;
        }
        $this->entityManager->flush();

        $names = function (string $direction): array {
            $column = static fn (string $data, bool $searchable): array => [
                'data' => $data,
                'name' => '',
                'searchable' => $searchable,
                'orderable' => true,
                'search' => ['value' => '', 'regex' => false],
            ];

            $this->client->request('POST', '/en/planned_build', [
                '_dt' => 'dt',
                'draw' => 1,
                'start' => 0,
                'length' => 10,
                'columns' => [
                    $column('name', true),
                    $column('project', false),
                    $column('numberOfBuilds', false),
                    $column('status', false),
                    $column('addedDate', false),
                    $column('info', false),
                ],
                'order' => [['column' => 0, 'dir' => $direction, 'name' => '']],
                'search' => ['value' => 'PBTO', 'regex' => false],
            ]);
            $this->assertTrue($this->client->getResponse()->isSuccessful());

            $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

            return array_map(static fn (array $row): string => strip_tags((string) $row['name']), $data['data']);
        };

        $this->assertSame(['PBTO a', 'PBTO b', 'PBTO c'], $names('asc'));
        $this->assertSame(['PBTO c', 'PBTO b', 'PBTO a'], $names('desc'));
    }

    public function testUsersWhoMayNotAddStockCanNotChooseALotForTheBuilds(): void
    {
        $project = $this->createProject('Planned build builds lot permission test', [
            ['PBLP part', 1.0, 5.0],
        ]);
        $build_part = $this->addBuildPart($project, 'PBLP builds part', 5.0);
        $builds_lot_id = $build_part->getPartLots()->first()->getID();
        $planned_build = $this->planProject($project, 'PBLP plan');
        $planned_build_id = $planned_build->getID();

        $this->loginUserWithPermissions('pblp_user', [
            'planned_builds' => ['read' => true, 'edit' => true],
            'parts_stock' => ['withdraw' => true, 'add' => false],
        ]);

        $crawler = $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build_id));
        $form = $crawler->filter('form[name="planned_project_build"]')->form();
        //Choosing a lot would add the builds to it, so it is not offered either
        $this->assertNotNull($crawler->filter('#planned_project_build_buildsPartLot')->attr('disabled'));

        //Even if they choose one anyway, it is ignored: the plan is built without adding the builds (instead of an error)
        $values = $form->getPhpValues();
        $values['planned_project_build']['buildsPartLot'] = (string) $builds_lot_id;
        $this->client->request('POST', $form->getUri(), $values);
        $this->assertTrue($this->client->getResponse()->isRedirect());

        $this->entityManager->clear();
        $this->assertSame(PlannedBuildStatus::BUILT, $this->entityManager->find(PlannedBuild::class, $planned_build_id)->getStatus());
        $this->assertEqualsWithDelta(5.0, $this->entityManager->find(PartLot::class, $builds_lot_id)->getAmount(), PHP_FLOAT_EPSILON);
        $this->entitiesToRemove = array_map(fn (object $entity): ?object => $this->entityManager->find($entity::class, $entity->getID()), $this->entitiesToRemove);
    }

    public function testPlanningNeedsThePermissionToReadParts(): void
    {
        $project = $this->createProject('Planned build plan permission test', [
            ['PBPP part', 1.0, 5.0],
        ]);

        //The planning page shows the parts and their stock, and the plan could not be viewed afterward
        $this->loginUserWithPermissions('pbpp_user', [
            'planned_builds' => ['read' => true, 'edit' => true, 'create' => true],
            'parts_stock' => ['reserve' => true],
            'parts' => ['read' => false],
        ]);

        $this->expectException(AccessDeniedException::class);
        $this->client->request('GET', sprintf('/en/project/%d/plan?n=1', $project->getID()));
    }

    public function testCancellingAPlanThatWasDeletedInTheMeantimeIsRefused(): void
    {
        //Get the service before the first request: the client reboots the kernel for every request
        $helper = self::getContainer()->get(ProjectPlanningHelper::class);

        $project = $this->createProject('Planned build cancel delete race test', [
            ['PBCD part', 1.0, 5.0],
        ]);
        $planned_build = $this->planProject($project, 'PBCD plan');
        $planned_build_id = $planned_build->getID();

        //Another request deletes the plan
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('DELETE FROM part_lot_reservations WHERE id_planned_build = ?', [$planned_build_id]);
        $connection->executeStatement('DELETE FROM planned_builds WHERE id = ?', [$planned_build_id]);

        $this->assertFalse($helper->cancelLocked($planned_build));

        $this->entitiesToRemove = array_values(array_filter($this->entitiesToRemove, static fn (object $entity): bool => $entity !== $planned_build));
        $this->entityManager->detach($planned_build);
    }

    /**
     * Creates a plan for the given BOM entry with a reservation of the given amount on the given lot (without checks).
     */
    private function createPlanWithReservation(string $name, ProjectBOMEntry $entry, PartLot $lot, float $amount): PlannedBuild
    {
        $plan = new PlannedBuild();
        $plan->setName($name);
        $plan->setProject($entry->getProject());
        $reservation = new PartLotReservation($plan, $entry, $lot, $amount);
        $plan->addReservation($reservation);
        $entry->addReservation($reservation);
        $lot->addReservation($reservation);
        $this->entityManager->persist($plan);
        $this->entityManager->flush();
        $this->entitiesToRemove[] = $plan;

        return $plan;
    }

    /**
     * Returns the names of the plans the missing parts report lists for the given plans.
     * @param  PlannedBuild[]  $plans
     * @return string[]
     */
    private function getPlansWithMissingParts(array $plans): array
    {
        $crawler = $this->client->request('GET', '/en/planned_build/missing_parts',
            ['plan' => array_map(static fn (PlannedBuild $plan): ?int => $plan->getID(), $plans)]);
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        //Each planned build with missing parts has a header row in the table, linking to it
        return $crawler->filter('tbody th a')->each(static fn ($node): string => trim($node->text()));
    }

    public function testMissingPartsCountAReducedLotOnlyOnce(): void
    {
        //Both plans need 4 pieces and reserved them on the same lot, whose stock was reduced to 5 (e.g. by a stocktake)
        $project_a = $this->createProject('Planned build reduced lot test A', [
            ['PBRL part', 4.0, 5.0],
        ]);
        $entry_a = $project_a->getBomEntries()->first();
        $part = $entry_a->getPart();
        $lot = $part->getPartLots()->first();

        $project_b = new Project();
        $project_b->setName('Planned build reduced lot test B');
        $entry_b = new ProjectBOMEntry();
        $entry_b->setPart($part);
        $entry_b->setQuantity(4.0);
        $project_b->addBomEntry($entry_b);
        $this->entityManager->persist($project_b);
        $this->entitiesToRemove[] = $project_b;

        $plans = [
            $this->createPlanWithReservation('PBRL plan A', $entry_a, $lot, 4.0),
            $this->createPlanWithReservation('PBRL plan B', $entry_b, $lot, 4.0),
        ];

        //Only 3 pieces are missing in total: they are listed for the older plan, the newer one gets the rest of the lot
        $this->assertSame(['PBRL plan A'], $this->getPlansWithMissingParts($plans));

        //With 3 more pieces in another lot, the older plan can be built, which gives the rest of the lot to the newer one
        $other_lot = new PartLot();
        $other_lot->setAmount(3.0);
        $part->addPartLot($other_lot);
        $this->entityManager->flush();
        $this->assertSame([], $this->getPlansWithMissingParts($plans));
    }

    public function testMissingPartsExplainThatAReservedLotExpired(): void
    {
        $project = $this->createProject('Planned build expired lot test', [
            ['PBEL part', 2.0, 5.0],
        ]);
        $planned_build = $this->planProject($project, 'PBEL plan');
        $lot_id = $project->getBomEntries()->first()->getPart()->getPartLots()->first()->getID();

        //The lot expires after planning, so the stock reserved on it can not be used anymore
        $this->entityManager->getConnection()->executeStatement('UPDATE part_lots SET expiration_date = ? WHERE id = ?', ['2000-01-01 00:00:00', $lot_id]);

        $this->assertSame(['PBEL plan'], $this->getPlansWithMissingParts([$planned_build]));
        $translator = self::getContainer()->get('translator');
        $this->assertStringContainsString($translator->trans('planned_build.missing_parts.reason.lot_unusable'), $this->client->getResponse()->getContent());

        //The lot is marked on the page of the plan, too
        $storage_cells = implode('', array_column($this->fetchPartsTable($planned_build->getID()), 'storage'));
        $this->assertSame(1, substr_count($storage_cells, sprintf('title="%s"', htmlspecialchars($translator->trans('planned_build.info.lot_unusable_hint')))));
    }

    public function testRemovingAReservedBOMEntryInTheProjectEditFormIsRefused(): void
    {
        $project = $this->createProject('Planned build BOM edit test', [
            ['PBBE part', 1.0, 5.0],
        ]);
        $this->planProject($project, 'PBBE plan');
        $entry_id = $project->getBomEntries()->first()->getID();

        $crawler = $this->client->request('GET', sprintf('/en/project/%d/edit', $project->getID()));
        $form = $crawler->filter('form[name="project_admin_form"]')->form();
        $values = $form->getPhpValues();
        $this->assertCount(1, $values['project_admin_form']['bom_entries']);
        //Remove the only (reserved) BOM entry
        unset($values['project_admin_form']['bom_entries']);
        $this->client->request('POST', $form->getUri(), $values);

        //The user is told why (instead of an error page), and nothing was deleted
        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertStringContainsString(
            self::getContainer()->get('translator')->trans('project.bom_entry.delete.blocked_by_reservations'),
            $this->client->getResponse()->getContent()
        );
        $this->assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM project_bom_entries WHERE id = ?', [$entry_id]));
    }

    public function testTheHistoryCanNotMoveReservedStockToAnotherPart(): void
    {
        $project = $this->createProject('Planned build revert test', [
            ['PBRV part', 1.0, 5.0],
        ]);
        $bom_entry = $project->getBomEntries()->first();
        $part = $bom_entry->getPart();
        $lot = $part->getPartLots()->first();
        $this->createPlanWithReservation('PBRV plan', $bom_entry, $lot, 1.0);
        $other_part = (new Part())->setName('PBRV other part')->setCategory($part->getCategory());
        $this->entityManager->persist($other_part);
        $this->entityManager->flush();
        array_unshift($this->entitiesToRemove, $other_part);

        $part_id = $part->getID();
        $other_part_id = $other_part->getID();

        //Changes that are not validated (like reverting an element via the history) are refused when they are saved
        foreach ([[PartLot::class, $lot->getID()], [ProjectBOMEntry::class, $bom_entry->getID()]] as [$class, $id]) {
            $element = $this->entityManager->find($class, $id);
            $element->setPart($this->entityManager->find(Part::class, $other_part_id));
            try {
                $this->entityManager->flush();
                $this->fail('Moving reserved stock to another part must be refused');
            } catch (ActiveReservationsException) {
                //Expected
            }
            //A failed flush closes the entity manager
            $this->entityManager = self::getContainer()->get('doctrine')->resetManager();
        }

        $this->entitiesToRemove = array_map(fn (object $entity): ?object => $this->entityManager->find($entity::class, $entity->getID()), $this->entitiesToRemove);
        $part = $this->entityManager->find(Part::class, $part_id);
        $connection = $this->entityManager->getConnection();
        $this->assertSame($part->getID(), (int) $connection->fetchOne('SELECT id_part FROM part_lots WHERE id = ?', [$lot->getID()]));
        $this->assertSame($part->getID(), (int) $connection->fetchOne('SELECT id_part FROM project_bom_entries WHERE id = ?', [$bom_entry->getID()]));
    }
}
