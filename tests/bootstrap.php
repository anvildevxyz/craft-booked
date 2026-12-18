<?php

/**
 * PHPUnit Bootstrap File
 *
 * Sets up the testing environment
 */

// Define test environment
define('CRAFT_TESTS_PATH', __DIR__);
define('CRAFT_STORAGE_PATH', __DIR__ . '/_craft/storage');
define('CRAFT_TEMPLATES_PATH', __DIR__ . '/_craft/templates');
define('CRAFT_CONFIG_PATH', __DIR__ . '/_craft/config');
define('CRAFT_MIGRATIONS_PATH', __DIR__ . '/_craft/migrations');
define('CRAFT_TRANSLATIONS_PATH', __DIR__ . '/_craft/translations');
define('CRAFT_VENDOR_PATH', dirname(__DIR__) . '/vendor');
define('CRAFT_BASE_PATH', dirname(__DIR__));

// Load Composer autoloader
require_once CRAFT_VENDOR_PATH . '/autoload.php';

// Define YII_DEBUG for testing
defined('YII_DEBUG') or define('YII_DEBUG', true);
defined('YII_ENV') or define('YII_ENV', 'test');

// Load Yii
require_once CRAFT_VENDOR_PATH . '/yiisoft/yii2/Yii.php';

// Craft 6 moved the global \Craft facade out of craftcms/cms entirely,
// into the yii2-adapter package instead (vendor/craftcms/cms/src/
// Craft.php simply doesn't exist there). Craft 5 still has it at the
// original path.
$craftFacade = CRAFT_VENDOR_PATH . '/craftcms/cms/src/Craft.php';
if (!file_exists($craftFacade)) {
    $craftFacade = CRAFT_VENDOR_PATH . '/craftcms/yii2-adapter/legacy/Craft.php';
}
require_once $craftFacade;

// Craft 6 only: craft\base\Element and friends (which this plugin's own
// classes extend/implement) only resolve to the real CraftCms\Cms\...
// classes once craftcms/yii2-adapter's class_alias() calls have run —
// normal app boot (Laravel's service-provider discovery) does this
// automatically, booting a bare yii\console\Application below does not.
// No-op on Craft 5, where the adapter isn't installed at all.
if (class_exists(\CraftCms\Yii2Adapter\ClassAliases::class)) {
    (new \CraftCms\Yii2Adapter\ClassAliases())->register();
}

// Craft 6's Craft::t() routes through a real Laravel Facade (I18N)
// instead of the old no-app-tolerant fallback — with no facade root
// set, it hard-throws ("A facade root has not been set") instead of
// returning the source string. Stand in a container binding a
// translate() that does the same placeholder interpolation Craft 5's
// fallback did. No-op on Craft 5, where illuminate/container isn't
// installed — checked directly rather than via Facade::class, which
// a Craft 5 vendor can still pull in transitively (e.g. via another
// package depending on illuminate/support) without the rest of
// Laravel being present.
if (class_exists(\Illuminate\Container\Container::class) && class_exists(\Illuminate\Support\Facades\Facade::class)) {
    $container = new \Illuminate\Container\Container();
    $container->instance(\CraftCms\Cms\Translation\I18N::class, new class() {
        public function translate(\Stringable|string|null $message, array $parameters = [], ?string $category = null, ?string $locale = null): string
        {
            $message = (string) $message;
            foreach ($parameters as $key => $value) {
                $message = str_replace('{' . $key . '}', (string) $value, $message);
            }

            return $message;
        }
    });
    \Illuminate\Support\Facades\Facade::setFacadeApplication($container);
}

// Create a minimal Yii application for testing
$config = [
    'id' => 'craft-test',
    'basePath' => CRAFT_BASE_PATH,
    'vendorPath' => CRAFT_VENDOR_PATH,
    'components' => [
        // Yii defaults silentExitOnException to YII_ENV_TEST, which is true here.
        // An uncaught throwable then renders and returns, leaving the exit code at
        // 0 — so a suite that dies while loading its test files reports success and
        // CI goes green having run nothing. Turned off so the run fails loudly.
        // See TestErrorHandler for the deprecations that used to kill it.
        'errorHandler' => [
            'class' => anvildev\booked\tests\Support\TestErrorHandler::class,
            'silentExitOnException' => false,
        ],
        'i18n' => [
            'class' => 'yii\i18n\I18N',
            'translations' => [
                'booked' => [
                    'class' => 'yii\i18n\PhpMessageSource',
                    'basePath' => CRAFT_BASE_PATH . '/src/translations',
                ],
            ],
        ],
    ],
];

new yii\console\Application($config);
