<?php

namespace Victual\Services\Database\Schema;

/**
 * The tree under db/pgsql/schema/: the only current definition of every view, function and trigger
 * (ADR-0060). Reading it checks the parts the order of application depends on; the rest of the
 * rules are .devtools/pgsql/check-schema-files.php's.
 */
class ManagedSchema
{
	/** Raised when the runner applies the same file differently, so that every object is applied again. */
	public const FORMAT_VERSION = 1;

	private const DIRECTORIES = [
		'functions' => ManagedObject::FUNCTION,
		'views' => ManagedObject::VIEW,
		'triggers' => ManagedObject::TRIGGER,
		'reconcilers' => ManagedObject::RECONCILER
	];

	/** @var array<string, ManagedObject> key => object, in the order the pass applies them */
	private array $Objects = [];

	/** @var array<string, string> key => the release that removed the object */
	private array $Tombstones = [];

	/** @var array<string, self> */
	private static array $Loaded = [];

	public static function DefaultPath(): string
	{
		return dirname(__DIR__, 3) . '/db/pgsql/schema';
	}

	/** Read once per process: the files of a running image do not change. */
	public static function Load(?string $path = null): self
	{
		$path ??= self::DefaultPath();

		return self::$Loaded[$path] ??= new self($path);
	}

	/**
	 * The digest of this image's files. The image build has already worked it out; a source
	 * checkout, whose files can change under it, reads them.
	 */
	public static function DigestOfThisImage(): string
	{
		return ImageKey::BuildInfo()['schema_digest'] ?? self::DigestOfFiles(self::DefaultPath());
	}

	/** What Digest() returns, without the parsing and sorting that every request would pay for. */
	public static function DigestOfFiles(string $path): string
	{
		return self::HashLines(array_map(fn ($file) => $file[0] . ' ' . $file[1] . ' ' . hash_file('sha256', $file[2]), self::Files($path)));
	}

	/** @return list<array{string, string, string}> The kind, name and path of every file of the tree */
	private static function Files(string $path): array
	{
		$files = [];

		foreach (self::DIRECTORIES as $directory => $kind)
		{
			foreach (glob($path . '/' . $directory . ($kind === ManagedObject::TRIGGER ? '/*/*.sql' : '/*.sql')) as $file)
			{
				$name = basename($file, '.sql');
				$files[] = [$kind, $kind === ManagedObject::TRIGGER ? basename(dirname($file)) . '/' . $name : $name, $file];
			}
		}

		return $files;
	}

	/** @param string[] $lines */
	private static function HashLines(array $lines): string
	{
		sort($lines, SORT_STRING);

		return hash('sha256', implode("\n", $lines));
	}

	public function __construct(string $path)
	{
		$byKind = array_fill_keys(array_values(self::DIRECTORIES), []);

		foreach (self::Files($path) as [$kind, $name, $file])
		{
			$text = file_get_contents($file);
			$byKind[$kind][$name] = new ManagedObject($kind, $name, $file, $text, self::ReadDepends($text), self::ReadOwner($text));
		}

		foreach (array_keys($byKind) as $kind)
		{
			ksort($byKind[$kind], SORT_STRING);
		}

		if ($byKind[ManagedObject::FUNCTION] === [] && $byKind[ManagedObject::VIEW] === [])
		{
			throw new SchemaReleaseException('No managed schema files were found in ' . $path);
		}

		// Functions, views, triggers, reconcilers: ADR-0060 decision 2.
		foreach ([ManagedObject::FUNCTION, ManagedObject::VIEW, ManagedObject::TRIGGER, ManagedObject::RECONCILER] as $kind)
		{
			foreach (self::Sort($byKind[$kind]) as $object)
			{
				$this->Objects[$object->Key()] = $object;
			}
		}

		$this->ReadTombstones($path . '/removed.list');
	}

	/** @return array<string, ManagedObject> */
	public function Objects(?string $kind = null): array
	{
		return $kind === null ? $this->Objects : array_filter($this->Objects, fn ($object) => $object->Kind === $kind);
	}

	public function Get(string $key): ?ManagedObject
	{
		return $this->Objects[$key] ?? null;
	}

	/** @return array<string, string> */
	public function Tombstones(): array
	{
		return $this->Tombstones;
	}

	/** One hash for the whole set of files; SchemaState::DIGEST_SQL computes the same from the database. */
	public function Digest(): string
	{
		$lines = [];

		foreach ($this->Objects as $object)
		{
			$lines[] = $object->Kind . ' ' . $object->Name . ' ' . $object->FileHash();
		}

		return self::HashLines($lines);
	}

	/**
	 * Every object $object's header names, directly or through another header. A name can be a
	 * view, a function or a reconciler.
	 *
	 * @return array<string, true> keys
	 */
	public function DependencyClosure(ManagedObject $object): array
	{
		$closure = [];
		$queue = $object->Depends;

		while (($name = array_pop($queue)) !== null)
		{
			foreach ([ManagedObject::FUNCTION, ManagedObject::VIEW, ManagedObject::RECONCILER] as $kind)
			{
				$dependency = $this->Objects[$kind . ':' . $name] ?? null;

				if ($dependency !== null && !isset($closure[$dependency->Key()]))
				{
					$closure[$dependency->Key()] = true;
					array_push($queue, ...$dependency->Depends);
				}
			}
		}

		return $closure;
	}

	/** @return string[] */
	public static function ReadDepends(string $text): array
	{
		preg_match_all('/^-- @depends:[ \t]*(.*)$/m', $text, $matches);
		$names = array_map('trim', explode(',', implode(',', $matches[1])));

		return array_values(array_unique(array_filter($names, fn ($name) => $name !== '')));
	}

	/** The role purpose in a file's "-- @owner: {{role:x}}" header, which every SECURITY DEFINER function has. */
	private static function ReadOwner(string $text): ?string
	{
		return preg_match('/^-- @owner:[ \t]*\{\{role:([a-z_]+)\}\}[ \t]*$/m', $text, $match) === 1 ? $match[1] : null;
	}

	/**
	 * Dependencies first, ties by name. Only names within the same kind order anything.
	 *
	 * @param array<string, ManagedObject> $objects
	 * @return ManagedObject[]
	 */
	private static function Sort(array $objects): array
	{
		$sorted = [];
		$visiting = [];

		$visit = function (string $name, array $path) use (&$visit, &$sorted, &$visiting, $objects)
		{
			if (isset($sorted[$name]))
			{
				return;
			}

			if (isset($visiting[$name]))
			{
				throw new SchemaReleaseException('The @depends headers form a cycle: ' . implode(' -> ', [...$path, $name]));
			}

			$visiting[$name] = true;

			foreach ($objects[$name]->Depends as $dependency)
			{
				if (isset($objects[$dependency]))
				{
					$visit($dependency, [...$path, $name]);
				}
			}

			unset($visiting[$name]);
			$sorted[$name] = $objects[$name];
		};

		foreach (array_keys($objects) as $name)
		{
			$visit((string)$name, []);
		}

		return array_values($sorted);
	}

	private function ReadTombstones(string $file): void
	{
		foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [] as $number => $line)
		{
			$line = trim($line);

			if ($line === '' || $line[0] === '#')
			{
				continue;
			}

			if (preg_match('/^((?:function|view|trigger|reconciler):\S+)\s+(\S+)$/', $line, $match) !== 1)
			{
				throw new SchemaReleaseException($file . ' line ' . ($number + 1) . ' is not "<kind>:<name> <release>": ' . $line);
			}

			if (isset($this->Objects[$match[1]]))
			{
				throw new SchemaReleaseException($match[1] . ' has a line in ' . $file . ' and a file. Remove one of them.');
			}

			$this->Tombstones[$match[1]] = $match[2];
		}
	}
}
