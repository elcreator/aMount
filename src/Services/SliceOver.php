<?php

namespace Elcreator\aMount\Services;

use RuntimeException;

/** The queue would kill this task soon: the run goes on in the next one, from the part that is kept. */
final class SliceOver extends RuntimeException
{
}
