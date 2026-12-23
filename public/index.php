<?php

declare(strict_types=1);

/**
 * Фронт-контроллер: все HTTP-запросы к API проходят через этот файл.
 */
require dirname(__DIR__) . '/bootstrap.php';

(new App\Core\App())->run();
