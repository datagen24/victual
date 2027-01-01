<?php

// The identifiers supported in managed object paths. PostgreSQL folds an unquoted name to
// lower case. Quotes preserve case, and the schema and object names are quoted separately.
const MANAGED_IDENTIFIER = '(?:"[A-Za-z_][\w$]*"|[A-Za-z_][\w$]*)';
const MANAGED_NAME = MANAGED_IDENTIFIER . '(?:\s*\.\s*' . MANAGED_IDENTIFIER . ')?';

function ManagedName(string $sql): string
{
	$parts = preg_split('/\s*\.\s*/', $sql);

	foreach ($parts as &$part)
	{
		$part = str_starts_with($part, '"') ? trim($part, '"') : strtolower($part);
	}

	return implode('.', $parts);
}
