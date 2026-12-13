<?php

declare(strict_types=1);

// Global names deliberately exercise the ambiguity between a short custom id
// and a case-insensitive global class/interface name.

interface GlobalCanonicalAliasInterface {}

class GlobalCanonicalAliasImplementation implements GlobalCanonicalAliasInterface {}
