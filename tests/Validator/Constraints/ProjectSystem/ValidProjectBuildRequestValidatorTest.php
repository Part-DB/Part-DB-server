<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Validator\Constraints\ProjectSystem;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\ProjectSystem\Project;
use App\Helpers\Projects\ProjectBuildRequest;
use App\Validator\Constraints\ProjectSystem\ValidProjectBuildRequest;
use App\Validator\Constraints\ProjectSystem\ValidProjectBuildRequestValidator;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

final class ValidProjectBuildRequestValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): ValidProjectBuildRequestValidator
    {
        return new ValidProjectBuildRequestValidator();
    }

    private function createBuildRequest(PartLot $builds_lot): ProjectBuildRequest
    {
        $build_part = new Part();
        $build_part->addPartLot($builds_lot);

        $project = new Project();
        $project->setBuildPart($build_part);

        $request = new ProjectBuildRequest($project, 1);
        $request->setBuildsPartLot($builds_lot);

        return $request;
    }

    public function testNullIsValid(): void
    {
        $this->validator->validate(null, new ValidProjectBuildRequest());
        $this->assertNoViolation();
    }

    public function testBuildsLotWithoutStorageLocationIsValid(): void
    {
        $this->validator->validate($this->createBuildRequest(new PartLot()), new ValidProjectBuildRequest());
        $this->assertNoViolation();
    }

    public function testBuildsLotInNonFullStorageLocationIsValid(): void
    {
        $lot = new PartLot();
        $lot->setStorageLocation(new StorageLocation());

        $this->validator->validate($this->createBuildRequest($lot), new ValidProjectBuildRequest());
        $this->assertNoViolation();
    }

    public function testBuildsLotInFullStorageLocationIsInvalid(): void
    {
        $location = new StorageLocation();
        $location->setIsFull(true);
        $lot = new PartLot();
        $lot->setStorageLocation($location);

        $this->validator->validate($this->createBuildRequest($lot), new ValidProjectBuildRequest());
        $this->buildViolation('validator.part_lot.location_full')
            ->atPath('property.path.buildsPartLot')
            ->assertRaised();
    }

    public function testBuildsLotWithUnknownInstockIsInvalid(): void
    {
        $lot = new PartLot();
        $lot->setInstockUnknown(true);

        $this->validator->validate($this->createBuildRequest($lot), new ValidProjectBuildRequest());
        $this->buildViolation('validator.project_build.builds_lot_instock_unknown')
            ->atPath('property.path.buildsPartLot')
            ->assertRaised();
    }

    public function testFullStorageLocationIsIgnoredIfBuildsAreNotAdded(): void
    {
        $location = new StorageLocation();
        $location->setIsFull(true);
        $lot = new PartLot();
        $lot->setStorageLocation($location);

        $request = $this->createBuildRequest($lot);
        $request->setAddBuildsToBuildsPart(false);

        $this->validator->validate($request, new ValidProjectBuildRequest());
        $this->assertNoViolation();
    }
}
