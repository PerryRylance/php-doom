<?php

namespace Doom;

/**
 * The viewer closed the connection: the game has nothing to show it to, and ends.
 */
final class ViewerGone extends \RuntimeException {}
