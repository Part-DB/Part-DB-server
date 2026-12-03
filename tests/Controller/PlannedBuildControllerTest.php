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
use App\Exceptions\PlanningStockConflictException;
use App\Helpers\Projects\PlanProjectRequest;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Services\ProjectSystem\ProjectPlanningHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class PlannedBuildControllerTest extends WebTestCase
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

        $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build->getID()));
        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $content = (string) $this->client->getResponse()->getContent();

        //The part without any lot must be listed too, and the user is told why nothing is reserved for it
        $this->assertStringContainsString('PBCT part without lots', $content);
        $this->assertStringContainsString('PBCT part with stock', $content);
        $this->assertStringContainsString('No stock lot yet', $content);
        //It can not be built, as the part without lots has no stock
        $this->assertStringContainsString('The following parts are still missing', $content);
    }

    public function testPartsListOfThePlannedBuildCanBeSorted(): void
    {
        $project = $this->createProject('Planned build sort test', [
            ['PBST bravo', 5.0, 10.0],
            ['PBST alpha', 1.0, 20.0],
            ['PBST charlie', 3.0, null],
        ]);
        $planned_build = $this->planProject($project, 'PBST plan');

        //The order in which the parts show up in the parts table
        $positions = function (string $query) use ($planned_build): array {
            $crawler = $this->client->request('GET', sprintf('/en/planned_build/%d%s', $planned_build->getID(), $query));
            $this->assertTrue($this->client->getResponse()->isSuccessful());

            return $crawler->filter('table tbody tr td:first-child a')->each(
                static fn ($link): string => str_replace('PBST ', '', trim($link->text()))
            );
        };

        $this->assertSame(['alpha', 'bravo', 'charlie'], $positions(''));
        $this->assertSame(['alpha', 'bravo', 'charlie'], $positions('?sort=name&dir=asc'));
        $this->assertSame(['charlie', 'bravo', 'alpha'], $positions('?sort=name&dir=desc'));
        //Needed: alpha 1, charlie 3, bravo 5
        $this->assertSame(['alpha', 'charlie', 'bravo'], $positions('?sort=needed&dir=asc'));
        $this->assertSame(['bravo', 'charlie', 'alpha'], $positions('?sort=needed&dir=desc'));
        //Stock: charlie 0 (no lot), bravo 10, alpha 20
        $this->assertSame(['charlie', 'bravo', 'alpha'], $positions('?sort=amount&dir=asc'));
        //Invalid values must not break the page
        $this->assertSame(['alpha', 'bravo', 'charlie'], $positions('?sort=%22%3E%3Cscript%3E&dir=sideways'));

        //The column headers link to the sorting
        $crawler = $this->client->request('GET', sprintf('/en/planned_build/%d?sort=name&dir=asc', $planned_build->getID()));
        $this->assertGreaterThan(0, $crawler->filter('th a[href*="sort=needed"]')->count());
        //The currently sorted column links to the reversed order
        $this->assertGreaterThan(0, $crawler->filter('th a[href*="sort=name"][href*="dir=desc"]')->count());
    }

    public function testBuildingAPlannedBuildKeepsItAsBuiltAndListsTheUsedParts(): void
    {
        $project = $this->createProject('Planned build build test', [
            ['PBBT part', 2.0, 10.0],
        ]);
        $planned_build = $this->planProject($project, 'PBBT plan');
        $planned_build_id = $planned_build->getID();

        $crawler = $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build_id));
        $form = $crawler->filter('form[name="build_planned_build"]')->form();
        $this->client->submit($form);
        $this->assertTrue($this->client->getResponse()->isRedirect());

        $this->entityManager->clear();
        $planned_build = $this->entityManager->find(PlannedBuild::class, $planned_build_id);
        $this->entitiesToRemove[] = $planned_build;

        //It is not deleted, but marked as built
        $this->assertInstanceOf(PlannedBuild::class, $planned_build);
        $this->assertSame(PlannedBuildStatus::BUILT, $planned_build->getStatus());
        $this->assertCount(0, $planned_build->getReservations());

        $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build_id));
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('PBBT part', $content);

        //A built plan can not be built or cancelled again (e.g. by submitting a stale page)
        $this->client->request('POST', sprintf('/en/planned_build/%d/cancel', $planned_build_id));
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

    public function testDeletingAProjectKeepsItsBuiltPlanWithoutProjectLink(): void
    {
        $project = $this->createProject('Planned build project delete test', [
            ['PBPD part', 1.0, 5.0],
        ]);
        $planned_build = $this->planProject($project, 'PBPD plan');
        $planned_build_id = $planned_build->getID();
        $project_id = $project->getID();

        $crawler = $this->client->request('GET', sprintf('/en/planned_build/%d', $planned_build_id));
        $this->client->submit($crawler->filter('form[name="build_planned_build"]')->form());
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

        $this->expectException(AccessDeniedException::class);
        try {
            $this->client->request('DELETE', sprintf('/en/planned_build/%d', $planned_build_id), ['_token' => 'invalid']);
        } finally {
            $this->entityManager->clear();
            //The plan is still active and its reservations are intact
            $plan = $this->entityManager->find(PlannedBuild::class, $planned_build_id);
            $this->assertSame(PlannedBuildStatus::PLANNED, $plan->getStatus());
            $this->assertCount(1, $plan->getReservations());
        }
    }

    public function testLockingAPlanForBuildingReloadsItsStatus(): void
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

        //Locking it for the build (what the build action does first) reloads it, so it is not built a second time
        $connection->beginTransaction();
        try {
            $helper->lockForBuild($plan);
            $this->assertSame(PlannedBuildStatus::BUILT, $plan->getStatus());
        } finally {
            $connection->rollBack();
        }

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
}
