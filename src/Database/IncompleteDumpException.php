<?php

namespace n5s\WpCliMove\Database;

use RuntimeException;

/**
 * A dump mysqldump did not finish writing
 */
final class IncompleteDumpException extends RuntimeException {
}
