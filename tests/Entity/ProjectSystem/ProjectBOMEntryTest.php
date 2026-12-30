<?php

declare(strict_types=1);

namespace App\Tests\Entity\ProjectSystem;

use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use Brick\Math\BigDecimal;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ProjectBOMEntryTest extends KernelTestCase
{
    public function testBuildsPartOfAProjectUsingThisProjectIsRejected(): void
    {
        self::bootKernel();
        $validator = self::getContainer()->get(ValidatorInterface::class);

        //A -> B -> C, so C must not use A
        $projects = [];
        $build_parts = [];
        foreach (['A', 'B', 'C'] as $name) {
            $project = new Project();
            $project->setName($name);
            $build_part = new Part();
            $project->setBuildPart($build_part);
            $projects[] = $project;
            $build_parts[] = $build_part;
        }
        $projects[0]->addBomEntry((new ProjectBOMEntry())->setPart($build_parts[1]));
        $projects[1]->addBomEntry((new ProjectBOMEntry())->setPart($build_parts[2]));

        $entry = (new ProjectBOMEntry())->setPart($build_parts[0]);
        $projects[2]->addBomEntry($entry);

        $violations = $validator->validate($entry);
        $messages = array_map(static fn ($violation): string => $violation->getMessageTemplate(), iterator_to_array($violations));
        $this->assertContains('project.bom_entry.circular_builds_part', $messages);

        //Without that entry, using C in A as well is fine
        $projects[2]->removeBomEntry($entry);
        $valid_entry = (new ProjectBOMEntry())->setPart($build_parts[2]);
        $projects[0]->addBomEntry($valid_entry);
        $messages = array_map(static fn ($violation): string => $violation->getMessageTemplate(), iterator_to_array($validator->validate($valid_entry)));
        $this->assertNotContains('project.bom_entry.circular_builds_part', $messages);
    }

    public function testSetPriceKeepsObjectIfValueIsUnchanged(): void
    {
        $entry = new ProjectBOMEntry();
        //SQLite returns numbers without trailing zeros
        $loaded = BigDecimal::of('0.1');
        $entry->setPrice($loaded);

        //Doctrine compares objects by identity, so the object must stay the same, if the value does not change
        $entry->setPrice(BigDecimal::of('0.10000'));
        $this->assertSame($loaded, $entry->getPrice());

        $entry->setPrice(BigDecimal::of('0.2'));
        $this->assertSame('0.2', (string) $entry->getPrice());

        $entry->setPrice(null);
        $this->assertNull($entry->getPrice());

        //A price of zero is not the same as no price
        $entry->setPrice(BigDecimal::zero());
        $this->assertSame('0', (string) $entry->getPrice());
    }
}
