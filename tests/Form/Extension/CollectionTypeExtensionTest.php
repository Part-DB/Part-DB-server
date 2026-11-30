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

namespace App\Tests\Form\Extension;

use App\Entity\Base\AbstractDBElement;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Part;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class CollectionTypeExtensionTest extends KernelTestCase
{
    private FormFactoryInterface $formFactory;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->formFactory = self::getContainer()->get('form.factory');
    }

    private function createParameter(int $id, string $name): PartParameter
    {
        $parameter = new PartParameter();
        $parameter->setName($name);

        //Simulate an element loaded from the database
        $reflection = new \ReflectionProperty(AbstractDBElement::class, 'id');
        $reflection->setValue($parameter, $id);

        return $parameter;
    }

    private function submitParameters(array $submittedParameters): array
    {
        $part = new Part();
        $part->setName('Test part');
        foreach (['A', 'B', 'C', 'D', 'E'] as $i => $name) {
            $part->addParameter($this->createParameter($i + 1, $name));
        }

        $form = $this->formFactory->createBuilder(FormType::class, $part, ['data_class' => Part::class, 'csrf_protection' => false])
            ->add('name', TextType::class)
            ->add('parameters', CollectionType::class, [
                'entry_type' => CollectionTypeExtensionTestParameterType::class,
                'allow_add' => true,
                'allow_delete' => true,
                'reindex_enable' => true,
                'by_reference' => false,
            ])
            ->getForm();

        $form->submit([
            'name' => 'Test part',
            'parameters' => $submittedParameters,
        ]);

        $this->assertFalse($form->isValid());

        //Collect the parameter entries which have errors (ignore unrelated errors like the missing category)
        $erroneousFields = [];
        foreach ($form->get('parameters')->getErrors(true) as $error) {
            $this->assertInstanceOf(FormError::class, $error);
            $erroneousFields[] = $error->getOrigin()?->getParent()?->getName();
        }

        return $erroneousFields;
    }

    /**
     * Regression test for #834 / #1258: After an element was deleted from the middle of a collection, the keys of the
     * entity collection have a gap. Validation errors must still be shown on the element that caused them, and not
     * on the following one.
     */
    public function testValidationErrorIsMappedToCorrectElementAfterDeletion(): void
    {
        //Delete parameter "B" and rename "D" to "C", so that "D" becomes a duplicate of "C"
        $this->assertSame(['db_4'], $this->submitParameters([
            'db_1' => ['name' => 'A'],
            'db_3' => ['name' => 'C'],
            'db_4' => ['name' => 'C'],
            'db_5' => ['name' => 'E'],
        ]));
    }

    public function testValidationErrorIsMappedToNewElementAfterDeletion(): void
    {
        //Delete parameter "B" and add a new parameter, which is a duplicate of "A"
        $this->assertSame(['7'], $this->submitParameters([
            'db_1' => ['name' => 'A'],
            'db_3' => ['name' => 'C'],
            'db_4' => ['name' => 'D'],
            'db_5' => ['name' => 'E'],
            '7' => ['name' => 'A'],
        ]));
    }
}

/**
 * Minimal parameter form, containing only the fields relevant for the uniqueness check.
 */
class CollectionTypeExtensionTestParameterType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => PartParameter::class]);
    }
}
