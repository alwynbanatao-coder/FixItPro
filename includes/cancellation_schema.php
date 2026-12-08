<?php

/** Read-only schema inspection. The installer supplies the canonical cancellation definitions. */
function cancellationSchemaMarkers(PDO $pdo): array
{
    $row = $pdo->query("SELECT
        EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='bookings' AND COLUMN_NAME='cancellation_policy_version') AS has_version,
        EXISTS(SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('booking_cancellation_policies','booking_cancellation_cases','booking_cancellation_events',
                'booking_policy_acknowledgments','booking_notification_outbox')) AS has_tables,
        EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings'
            AND (COLUMN_NAME='proposed_policy_agreed_at' OR (COLUMN_NAME='status' AND COLUMN_TYPE LIKE '%ended_early%'))) AS has_markers")->fetch();
    if (!$row) throw new RuntimeException('Could not verify the cancellation schema.');
    return $row;
}

function cancellationSchemaIsLegacy(PDO $pdo): bool
{
    $row = cancellationSchemaMarkers($pdo);
    return !(bool)$row['has_version'] && !(bool)$row['has_tables'] && !(bool)$row['has_markers'];
}

function cancellationSqlType(string $value): string
{
    if (strncasecmp($value,'enum(',5) === 0) return 'enum' . substr($value,4);
    $value = strtolower($value);
    return preg_replace('/\b(bigint|int)\(\d+\)/', '$1', $value);
}

function cancellationSqlExpression(?string $value): string
{
    $parts = preg_split("/('(?:''|[^'])*')/", $value ?? '', -1, PREG_SPLIT_DELIM_CAPTURE);
    foreach ($parts as $index=>$part) {
        if ($index % 2 === 0) $parts[$index] = preg_replace('/[\s`]+/', '', strtolower($part));
    }
    return implode('', $parts);
}

function cancellationColumnSpec(string $sql): array
{
    if (!preg_match('/^([a-z]+(?:\([^)]*\))?(?: unsigned)?)(?=\s|$)/i', $sql, $type)) {
        throw new RuntimeException('Invalid column in the cancellation schema specification.');
    }
    preg_match('/\bCOLLATE (\w+)/i', $sql, $collation);
    preg_match('/\bDEFAULT (\x27[^\x27]*\x27|NULL|\d+)/i', $sql, $default);
    preg_match('/\bAS \((.*)\) PERSISTENT$/i', $sql, $generated);
    return [
        'type'=>cancellationSqlType($type[1]),
        'nullable'=>!preg_match('/\bNOT NULL\b|\bPRIMARY KEY\b/i', $sql),
        'collation'=>$collation[1] ?? (preg_match('/^(?:char|varchar|text|enum)/i', $type[1]) ? 'utf8mb4_unicode_ci' : null),
        'default'=>isset($default[1]) && strcasecmp($default[1], 'NULL') !== 0 ? $default[1] : null,
        'generated'=>cancellationSqlExpression($generated[1] ?? null),
        'auto_increment'=>stripos($sql, 'AUTO_INCREMENT') !== false,
    ];
}

function cancellationSchemaSpec(string $installer): array
{
    $sections = explode('-- Apply to the selected schema after booking receipts and notification deduplication.', $installer, 2);
    if (count($sections) !== 2) throw new RuntimeException('Cancellation schema is missing from the installer.');
    [$base,$migration] = $sections;
    $columns = $indexes = $foreign = $triggers = [];
    $prerequisite = [
        'bookings'=>['id','customer_id','worker_id','request_key','request_fingerprint','status'],
        'users'=>['id'], 'complaints'=>['id'], 'notifications'=>['dedupe_key'],
    ];
    foreach ($prerequisite as $table=>$names) {
        if (!preg_match('/^CREATE TABLE IF NOT EXISTS `' . $table . '` \(\R(.*?)^\) ENGINE=/ms', $base, $m)) {
            throw new RuntimeException('Cancellation prerequisite definition is missing.');
        }
        foreach ($names as $name) {
            if (!preg_match('/^\s+`' . $name . '` (.*),?$/m', $m[1], $definition)) {
                throw new RuntimeException('Cancellation prerequisite column is missing.');
            }
            $columns[$table][$name] = cancellationColumnSpec(rtrim($definition[1], ",\r "));
        }
    }
    $indexes['bookings']['uq_booking_customer_request'] = [true,['customer_id','request_key']];
    $indexes['notifications']['uq_notifications_dedupe_key'] = [true,['dedupe_key']];
    $legacyColumns = $columns;
    if (!preg_match_all('/^CREATE TABLE IF NOT EXISTS (booking_\w+) \(\R(.*?)^\) ENGINE=/ms', $migration, $tables, PREG_SET_ORDER) || count($tables) !== 5) {
        throw new RuntimeException('Cancellation table definitions are incomplete.');
    }
    foreach ($tables as [,$table,$body]) {
        foreach (preg_split('/\R/', trim($body)) as $line) {
            $line = rtrim(trim($line), ',');
            if (preg_match('/^(UNIQUE )?KEY (\w+) \(([^)]+)\)$/', $line, $m)) {
                $indexes[$table][$m[2]] = [$m[1] !== '',explode(',', $m[3])];
            } elseif (preg_match('/^CONSTRAINT (\w+) FOREIGN KEY \((\w+)\) REFERENCES (\w+)\((\w+)\)$/', $line, $m)) {
                $foreign[$table][$m[1]] = [$m[2],$m[3],$m[4]];
            } elseif (preg_match('/^(\w+) (.+)$/', $line, $m)) {
                $columns[$table][$m[1]] = cancellationColumnSpec($m[2]);
                if (str_contains($m[2], 'PRIMARY KEY')) $indexes[$table]['PRIMARY'] = [true,[$m[1]]];
            } else {
                throw new RuntimeException('Unrecognized cancellation table definition.');
            }
        }
    }
    if (!preg_match_all('/^  (?:MODIFY COLUMN|ADD COLUMN IF NOT EXISTS) (\w+) (.*),$/m', $migration, $altered, PREG_SET_ORDER) || count($altered) !== 3) {
        throw new RuntimeException('Cancellation booking alterations are incomplete.');
    }
    foreach ($altered as [,$name,$definition]) $columns['bookings'][$name] = cancellationColumnSpec($definition);
    $foreign['bookings']['fk_booking_cancellation_policy'] = ['cancellation_policy_version','booking_cancellation_policies','version'];
    if (!preg_match_all('/^CREATE TRIGGER IF NOT EXISTS (\w+)\R\s+BEFORE (UPDATE|DELETE) ON booking_cancellation_policies FOR EACH ROW\R\s+(SIGNAL [^\r\n]+);[ \t]*\r?$/m',
        $migration, $triggerMatches, PREG_SET_ORDER) || count($triggerMatches) !== 2) {
        throw new RuntimeException('Cancellation policy triggers are incomplete.');
    }
    foreach ($triggerMatches as [,$name,$event,$action]) $triggers[$name] = [$event,cancellationSqlExpression($action)];
    return compact('columns','indexes','foreign','triggers','legacyColumns');
}

/** Returns only names and issue categories, never credentials or row data. */
function verifyCancellationSchema(PDO $pdo, string $mode): array
{
    if (!in_array($mode,['pre','post'],true)) throw new InvalidArgumentException('Choose pre or post verification.');
    $installer = file_get_contents(__DIR__ . '/../db/install.sql');
    if ($installer === false) throw new RuntimeException('Cannot read the installer.');
    $spec = cancellationSchemaSpec($installer);
    $legacy = cancellationSchemaIsLegacy($pdo);
    $wanted = $legacy ? $spec['legacyColumns'] : $spec['columns'];
    $issues = $legacy && $mode === 'post' ? ['Cancellation schema is absent.'] : [];
    $names = array_keys($spec['columns']);
    $scope = implode(',',array_map(static fn(string $name): string => "'" . $name . "'", $names));
    $tables = $pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($scope)")->fetchAll(PDO::FETCH_KEY_PAIR);
    $seen = [];
    foreach ($pdo->query("SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLLATION_NAME,COLUMN_DEFAULT,EXTRA,GENERATION_EXPRESSION
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($scope)") as $row) {
        $seen[$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
    }
    foreach ($wanted as $table=>$columns) {
        if (strcasecmp($tables[$table] ?? '', 'InnoDB') !== 0) {
            $issues[] = "Missing or incompatible table $table.";
            if (!isset($tables[$table])) continue;
        }
        if (!isset($spec['legacyColumns'][$table]) && array_diff_key($seen[$table] ?? [],$columns)) {
            $issues[] = "Unexpected column definition in $table.";
        }
        foreach ($columns as $name=>$definition) {
            $row = $seen[$table][$name] ?? null;
            $actual = $row ? [
                'type'=>cancellationSqlType($row['COLUMN_TYPE']),
                'nullable'=>$row['IS_NULLABLE'] === 'YES',
                'collation'=>$row['COLLATION_NAME'],
                'default'=>$row['COLUMN_DEFAULT'] === 'NULL' ? null : $row['COLUMN_DEFAULT'],
                'generated'=>cancellationSqlExpression($row['GENERATION_EXPRESSION']),
                'auto_increment'=>stripos($row['EXTRA'], 'auto_increment') !== false,
            ] : null;
            // The offer-status migration is independent of cancellation. Both
            // the original and extended booking enums are valid here.
            if ($table === 'bookings' && $name === 'status' && $actual !== null) {
                $actual['type'] = str_replace(",'unavailable_conflict')", ')', $actual['type']);
                $definition['type'] = str_replace(",'unavailable_conflict')", ')', $definition['type']);
            }
            if ($actual !== $definition || ($definition['generated'] !== '' && !str_contains($row['EXTRA'],'STORED GENERATED'))) {
                $issues[] = "Missing or incompatible column $table.$name.";
            }
        }
    }
    if (isset($seen['bookings']['status']) && $pdo->query("SELECT 1 FROM bookings WHERE status='' LIMIT 1")->fetchColumn()) {
        $issues[] = 'Existing booking rows contain an invalid status value.';
    }
    $seen = [];
    foreach ($pdo->query("SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,COLUMN_NAME,SUB_PART FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($scope) ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX") as $row) {
        $index = &$seen[$row['TABLE_NAME']][$row['INDEX_NAME']];
        $index[0] = !(bool)$row['NON_UNIQUE'];
        $index[1][] = $row['SUB_PART'] === null ? $row['COLUMN_NAME'] : null;
        unset($index);
    }
    foreach ($spec['indexes'] as $table=>$indexes) {
        if (!isset($wanted[$table])) continue;
        foreach ($indexes as $name=>$definition) {
            if (($seen[$table][$name] ?? null) !== $definition) $issues[] = "Missing or incompatible index $table.$name.";
        }
    }
    if (!$legacy) {
        $seen = [];
        foreach ($pdo->query("SELECT k.TABLE_NAME,k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,
            k.REFERENCED_TABLE_SCHEMA=DATABASE() AS local_reference,r.UPDATE_RULE,r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
            WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME IN ($scope)") as $row) {
            $seen[$row['TABLE_NAME']][$row['CONSTRAINT_NAME']][] = [
                $row['COLUMN_NAME'],$row['REFERENCED_TABLE_NAME'],$row['REFERENCED_COLUMN_NAME'],
                (bool)$row['local_reference'],$row['UPDATE_RULE'],$row['DELETE_RULE'],
            ];
        }
        foreach ($spec['foreign'] as $table=>$keys) {
            foreach ($keys as $name=>$definition) {
                if (($seen[$table][$name] ?? null) !== [[...$definition,true,'RESTRICT','RESTRICT']]) {
                    $issues[] = "Missing or incompatible foreign key $table.$name.";
                }
            }
        }
    }
    $seen = [];
    foreach ($pdo->query("SELECT TRIGGER_NAME,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_TIMING,ACTION_STATEMENT
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND
        (EVENT_OBJECT_TABLE='booking_cancellation_policies' OR TRIGGER_NAME IN ('booking_policy_no_update','booking_policy_no_delete'))") as $row) {
        $seen[$row['TRIGGER_NAME']] = [$row['EVENT_MANIPULATION'],cancellationSqlExpression($row['ACTION_STATEMENT']),
            $row['EVENT_OBJECT_TABLE'],$row['ACTION_TIMING']];
    }
    if ($legacy && $seen) $issues[] = 'Legacy schema contains unexpected cancellation triggers.';
    if (!$legacy) {
        foreach ($spec['triggers'] as $name=>$definition) {
            if (($seen[$name] ?? null) !== [...$definition,'booking_cancellation_policies','BEFORE']) {
                $issues[] = "Missing, invisible, or incompatible trigger $name.";
            }
        }
        if (array_diff_key($seen,$spec['triggers'])) $issues[] = 'Unexpected cancellation policy trigger.';
    }
    return ['state'=>$issues ? 'incompatible' : ($legacy ? 'legacy' : 'complete'), 'issues'=>$issues];
}
