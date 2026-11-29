<?php

/*
 * Foliore Web, free software under the GNU General Public License version 3
 * (see LICENSE).
 *
 * Every page and API call starts here. Upload this folder to a PHP 8.1+
 * server and open it in a browser: the installer runs on the first visit.
 */

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

(new Foliore\App(FOLIORE_ROOT))->handle(Foliore\Http\Request::fromGlobals())->send();
