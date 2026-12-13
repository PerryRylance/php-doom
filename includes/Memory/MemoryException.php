<?php

namespace PerryRylance\PhpDoom\Memory;

use RuntimeException;

/**
 * Something the translated program did to the emulated memory that real hardware would have
 * faulted on: a null dereference, a read past the end, an unterminated string.
 */
final class MemoryException extends RuntimeException {}
