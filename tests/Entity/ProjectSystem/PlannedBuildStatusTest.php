<?php

declare(strict_types=1);

namespace App\Tests\Entity\ProjectSystem;

use App\Entity\ProjectSystem\PlannedBuildStatus;
use PHPUnit\Framework\TestCase;

final class PlannedBuildStatusTest extends TestCase
{
    public function testGetBadgeClass(): void
    {
        $this->assertSame('text-bg-primary', PlannedBuildStatus::PLANNED->getBadgeClass());
        $this->assertSame('text-bg-success', PlannedBuildStatus::BUILT->getBadgeClass());
        $this->assertSame('text-bg-secondary', PlannedBuildStatus::CANCELLED->getBadgeClass());
    }
}
