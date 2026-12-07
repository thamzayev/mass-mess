<?php

namespace App\Services\ExternalDatabase;

use RuntimeException;

/**
 * A connection or query problem on an external database. The message is shown to the user.
 */
class ExternalDatabaseException extends RuntimeException {}
