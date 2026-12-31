<?php

namespace Elcreator\aMount\Services;

use RuntimeException;

/** Between two tries of a file the account behind the run lost what the run needs: the whole run ends. */
final class AccessLost extends RuntimeException
{
}
