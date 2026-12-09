<?php

/**
 * Declared locales and their domains.
 *
 * The compiler and the file loader read this instead of scanning `resources/lang`, which is what
 * keeps locale resolution from becoming a directory listing on the request path. A locale or
 * domain absent here is not resolvable, so a request-derived locale never reaches the filesystem.
 *
 * @return array<string, list<string>>
 */

declare(strict_types=1);

return [
    'en' => ['default', 'admin', 'installer', 'mail', 'mcp', 'validation'],
];
