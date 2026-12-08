<?php
/**
 * RETIRED: historical one-off cleanup targeted fixed database IDs and shared
 * application uploads. The original source is preserved in the Task 5.5.2
 * external checkpoint and Git history. Do not re-enable this script.
 *
 * No bootstrap, DB connection, fixture root, file path, flag, or environment
 * variable is accepted. Thus the permitted mutation boundary is empty:
 * traversal, symlinks and junctions cannot select any deletion target.
 *
 * Any future cleanup requires a separately reviewed synthetic-fixture tool:
 * explicit authorization of a dedicated root and exact fixture manifest,
 * canonical root/target containment, and rejection of traversal, symlinks,
 * junctions and shared application paths before any operation.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Legacy cleanup is retired.');
}
fwrite(STDERR, "Legacy cleanup is retired. No database or filesystem changes were performed.\n");
exit(2);
