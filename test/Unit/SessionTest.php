<?php

/**
 * Copyright 2026 The Horde Project
 *
 * See the enclosed file LICENSE for license information (ASL).  If you
 * did not receive this file, see http://www.horde.org/licenses/apache.
 *
 * @category   Horde
 * @package    Ingo
 * @subpackage UnitTests
 */

namespace Horde\Ingo\Test\Unit;

use Ingo_Session;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/Session.php';

class SessionTestHelper extends Ingo_Session
{
    public static function mapLockedCategories(array $prefConfig)
    {
        return parent::_mapLockedCategories($prefConfig);
    }
}

/**
 * @coversNothing
 */
class SessionTest extends TestCase
{
    public function testConfigLockFiltersCategoryEvenIfPrefsObjectDoesNot(): void
    {
        $GLOBALS['prefs'] = new class {
            public function isLocked($key)
            {
                return false;
            }
        };

        $this->assertSame(
            ['Ingo_Rule_System_Spam'],
            SessionTestHelper::mapLockedCategories([
                'spam' => ['locked' => true],
            ])
        );
    }
}
