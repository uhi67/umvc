<?php
/**
 * Bootstrap for PHPStan static analysis only (see phpstan.neon).
 * Declares the runtime constants which are normally defined by App during the application startup.
 */
defined('ENV') || define('ENV', 'development');
defined('ENV_DEV') || define('ENV_DEV', true);
