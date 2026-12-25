<?php
/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2026 51 Degrees Mobile Experts Limited, Davidson House,
 * Forbury Square, Reading, Berkshire, United Kingdom RG1 3EU.
 *
 * This Original Work is licensed under the European Union Public Licence
 * (EUPL) v.1.2 and is subject to its terms as set out below.
 *
 * If a copy of the EUPL was not distributed with this file, You can obtain
 * one at https://opensource.org/licenses/EUPL-1.2.
 *
 * The 'Compatible Licences' set out in the Appendix to the EUPL (as may be
 * amended by the European Commission) shall be deemed incompatible for
 * the purposes of the Work and the provisions of the compatibility
 * clause in Article 5 of the EUPL shall not apply.
 *
 * If using the Work as, or as part of, a network application, by
 * including the attribution notice(s) required under Article 5 of the EUPL
 * in the end user terms of the application under an appropriate heading,
 * such notice(s) shall fulfill the requirements of that article.
 * ********************************************************************* */

declare(strict_types=1);

namespace fiftyone\pipeline\engines\tests;

use fiftyone\pipeline\engines\AspectDataDictionary;
use fiftyone\pipeline\engines\Engine;
use PHPUnit\Framework\TestCase;

/**
 * Element Data gives every value it holds, an empty list, false, 0 and an
 * empty string among them, and gives the missing property message only for
 * a name it does not hold. A value a Flow Element that shares the data set
 * is given in place of the one held, or of the message.
 */
class AspectDataValuesTests extends TestCase
{
    private static function data(): AspectDataDictionary
    {
        $engine = new class () extends Engine {
            public string $dataKey = 'test';
        };

        return new AspectDataDictionary($engine, [
            'list' => [],
            'flag' => false,
            'count' => 0,
            'decimal' => 0.0,
            'text' => '',
            'zero' => '0',
        ]);
    }

    public function testAnEmptyOrFalseValueIsAValue(): void
    {
        $data = self::data();

        $this->assertSame([], $data->get('list'));
        $this->assertFalse($data->get('flag'));
        $this->assertSame(0, $data->get('count'));
        $this->assertSame(0.0, $data->get('decimal'));
        $this->assertSame('', $data->get('text'));
        $this->assertSame('0', $data->get('zero'));
    }

    public function testANameTheDataDoesNotHoldIsMissing(): void
    {
        $this->expectExceptionMessage(
            "Property 'absent' not found in data for element 'test'."
        );

        self::data()->get('absent');
    }

    public function testAValueSetByASharingElementIsReadInPlaceOfTheOneHeld(): void
    {
        $data = self::data();

        $this->assertTrue($data->setPropertyValue('Flag', true));

        $this->assertTrue($data->get('flag'));
        $this->assertTrue($data->get('FLAG'));
        $this->assertTrue($data->asDictionary()['flag']);
        $this->assertSame(0, $data->get('count'));
    }

    public function testAValueSetForANameTheDataDoesNotHoldIsGiven(): void
    {
        $data = self::data();

        $data->setPropertyValue('IsCrawler', true);

        $this->assertTrue($data->get('iscrawler'));
        $this->assertTrue($data->asDictionary()['iscrawler']);
    }
}
