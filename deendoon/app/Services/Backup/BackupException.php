<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * A backup, restore or retention step that could not be completed. The
 * message is safe to show an operator: it never contains credentials.
 */
class BackupException extends RuntimeException {}
