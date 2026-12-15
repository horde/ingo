<?php

/**
 * Copyright 2014-2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (ASL).  If you
 * did not receive this file, see http://www.horde.org/licenses/apache.
 *
 * @category  Horde
 * @copyright 2014-2017 Horde LLC
 * @license   http://www.horde.org/licenses/apache ASL
 * @package   Ingo
 */

/**
 * Initialize session data for Ingo.
 *
 * @author    Michael Slusarz <slusarz@horde.org>
 * @category  Horde
 * @copyright 2014-2017 Horde LLC
 * @license   http://www.horde.org/licenses/apache ASL
 * @package   Ingo
 */
class Ingo_Session
{
    /**
     * Preferences that disable corresponding rule categories.
     *
     * @var array
     */
    protected const LOCKED_PREFS = [
        'blacklist' => 'Ingo_Rule_System_Blacklist',
        'forward' => 'Ingo_Rule_System_Forward',
        'spam' => 'Ingo_Rule_System_Spam',
        'vacation' => 'Ingo_Rule_System_Vacation',
        'whitelist' => 'Ingo_Rule_System_Whitelist',
        'redirect' => 'Ingo_Rule_User_Redirect',
        'redirectkeep' => 'Ingo_Rule_User_RedirectKeep',
    ];

    /**
     * Cached list of locked rule categories.
     *
     * @var array|null
     */
    protected static $_lockedCategories;

    /**
     * Create an ingo session.
     *
     * Session entries:
     * <pre>
     *   - backend: (array) The backend configuration to use.
     *   - change: (integer) The timestamp of the last time the rules were
     *             altered.
     *   - personal_share: (string) Personal share signature.
     *   - storage: (array) Used by Ingo_Storage for caching data.
     *   - script_categories_all: (array) All categories supported by the
     *                            configured script drivers.
     *   - script_categories: (array) The list of available categories for the
     *                        Ingo_Script driver in use.
     * </pre>
     *
     * @throws Ingo_Exception
     */
    public static function create()
    {
        global $injector, $registry, $session;

        /* _getBackend() will throw an Exception, so do these first as errors
         * are fatal. */
        foreach (array_filter(self::_getBackend()) as $key => $val) {
            $session->set('ingo', 'backend/' . $key, $val);
        }

        /* Set the list of categories this driver supports. */
        $categories = self::_getSupportedCategories();
        $session->set('ingo', 'script_categories_all', $categories);
        $session->set(
            'ingo',
            'script_categories',
            array_values(array_diff($categories, self::_getLockedCategories()))
        );

        /* Create shares if necessary. */
        $factory = $injector->getInstance('Ingo_Factory_Transport');
        foreach ($session->get('ingo', 'backend/transport', Horde_Session::TYPE_ARRAY) as $transport) {
            if ($factory->create($transport)->supportShares()) {
                $shares = $injector->getInstance('Horde_Core_Factory_Share')->create();

                /* If personal share doesn't exist then create it. */
                $sig = $session->get('ingo', 'backend/id') . ':' . $registry->getAuth();
                if (!$shares->exists($sig)) {
                    $identity = $injector->getInstance('Horde_Core_Factory_Identity')->create();
                    $name = $identity->getValue('fullname');
                    if (trim($name) == '') {
                        $name = $registry->getAuth('original');
                    }

                    $shares->addShare(
                        $shares->newShare($registry->getAuth(), $sig, $name)
                    );
                }

                $session->set('ingo', 'personal_share', $sig);
                break;
            }
        }
    }

    /**
     * Return available categories, applying current preference locks.
     *
     * Reapply locks because the session's category list may predate a
     * configuration change.
     *
     * @return array
     */
    public static function getCategories()
    {
        global $session;

        $categories = $session->get('ingo', 'script_categories_all');
        if (!is_array($categories)) {
            $categories = self::_getSupportedCategories();
            $session->set('ingo', 'script_categories_all', $categories);
        }

        return array_values(array_diff(
            $categories,
            self::_getLockedCategories()
        ));
    }

    /**
     * Return categories supported by the configured script drivers.
     *
     * @return array
     */
    protected static function _getSupportedCategories()
    {
        global $injector;

        $categories = [];
        foreach ($injector->getInstance('Ingo_Factory_Script')->createAll() as $script) {
            $categories = array_merge(
                $categories,
                $script->availableActions(),
                $script->availableCategories()
            );
        }

        return array_values(array_unique($categories));
    }

    /**
     * Return categories disabled by preference locks.
     *
     * Read the preference definitions as well as Horde_Prefs because
     * preferences without a stored value are not represented as locked there.
     *
     * @return array
     */
    protected static function _getLockedCategories()
    {
        global $prefs;

        if (!is_null(self::$_lockedCategories)) {
            return self::$_lockedCategories;
        }

        $config = new Horde_Registry_LoadConfig('ingo', 'prefs.php', '_prefs');
        self::$_lockedCategories = self::_mapLockedCategories(
            $config->config['_prefs'] ?? []
        );

        return self::$_lockedCategories;
    }

    /**
     * Map configured preference locks to rule categories.
     *
     * @param array $prefConfig  The application preference definitions.
     *
     * @return array
     */
    protected static function _mapLockedCategories(array $prefConfig)
    {
        global $prefs;

        $locked = [];

        foreach (self::LOCKED_PREFS as $key => $category) {
            if ($prefs->isLocked($key)
                || !empty($prefConfig[$key]['locked'])) {
                $locked[] = $category;
            }
        }

        return $locked;
    }

    /**
     * Determine the backend to use.
     *
     * This decision is based on the global 'SERVER_NAME' and 'HTTP_HOST'
     * server variables and the contents of the 'preferred' either field
     * in the backend's definition.  The 'preferred' field may take a
     * single value or an array of multiple values.
     *
     * @return array  The backend entry.
     * @throws Ingo_Exception
     */
    protected static function _getBackend()
    {
        $backend = null;

        foreach (Ingo::loadBackends() as $name => $val) {
            $val['id'] = $name;

            if (!isset($backend)) {
                $backend = $val;
            } elseif (!empty($val['preferred'])) {
                if (is_array($val['preferred'])) {
                    foreach ($val['preferred'] as $v) {
                        if (($v == $_SERVER['SERVER_NAME'])
                            || ($v == $_SERVER['HTTP_HOST'])) {
                            $backend = $val;
                        }
                    }
                } elseif (($val['preferred'] == $_SERVER['SERVER_NAME'])
                          || ($val['preferred'] == $_SERVER['HTTP_HOST'])) {
                    $backend = $val;
                }
            }
        }

        /* Check for valid backend configuration. */
        if (is_null($backend)) {
            throw new Ingo_Exception(_("No backend configured for this host"));
        }

        foreach (['script', 'transport'] as $val) {
            if (empty($backend[$val])) {
                throw new Ingo_Exception(sprintf(_("No \"%s\" element found in backend configuration."), $val));
            }
        }

        return $backend;
    }

}
