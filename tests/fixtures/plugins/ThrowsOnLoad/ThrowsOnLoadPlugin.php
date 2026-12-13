<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\ThrowsOnLoad;

use Error;

// Including this file fails, as a plugin with a missing dependency or a fatal mistake would.
throw new Error('ThrowsOnLoad: the entry file cannot be included.');
