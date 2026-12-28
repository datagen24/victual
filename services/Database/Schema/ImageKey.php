<?php

namespace Victual\Services\Database\Schema;

/**
 * Which of two builds is the later one (ADR-0060 decision 7): the release version, then the
 * commit time, because builds between two releases share a version.
 *
 * The image build writes build-info.php next to version.json. A source checkout has none, and so
 * has a version and no commit time.
 */
class ImageKey
{
	public function __construct(
		public readonly string $Version,
		public readonly ?string $Revision = null,
		public readonly ?int $CommitTime = null
	)
	{
	}

	/** The contents of build-info.php, or an empty array outside a built image. */
	public static function BuildInfo(?string $root = null): array
	{
		$file = ($root ?? dirname(__DIR__, 3)) . '/build-info.php';

		return is_file($file) ? (array)require $file : [];
	}

	public static function OfThisImage(?string $root = null): self
	{
		$root ??= dirname(__DIR__, 3);
		$build = self::BuildInfo($root);
		$version = json_decode(file_get_contents($root . '/version.json'), true, flags: JSON_THROW_ON_ERROR)['Version'];

		return new self($version, $build['revision'] ?? null, isset($build['commit_time']) ? (int)$build['commit_time'] : null);
	}

	/**
	 * X.Y.Z as numbers and then the hotfix number: "-MVP" is the release itself and "-hotfixN"
	 * comes after it. Null for any other form, which has no order.
	 *
	 * @return int[]|null
	 */
	public static function ParseVersion(string $version): ?array
	{
		if (preg_match('/^v?(\d+)\.(\d+)\.(\d+)(?:-MVP|-hotfix(\d+))?$/', $version, $match) !== 1)
		{
			return null;
		}

		return [(int)$match[1], (int)$match[2], (int)$match[3], (int)($match[4] ?? 0)];
	}

	/** Negative, zero or positive as this build is earlier than, level with or later than $other; null when there is no order. */
	public function Compare(self $other): ?int
	{
		$own = self::ParseVersion($this->Version);
		$others = self::ParseVersion($other->Version);

		if ($own === null || $others === null)
		{
			return null;
		}

		if ($own !== $others)
		{
			return $own <=> $others;
		}

		return $this->CommitTime === null || $other->CommitTime === null ? null : $this->CommitTime <=> $other->CommitTime;
	}

	/** Why this build may not replace the files $recorded applied, or null when it may. */
	public function RefusalAgainst(self $recorded): ?string
	{
		$order = $this->Compare($recorded);

		if ($order !== null && $order > 0)
		{
			return null;
		}

		$reason = match (true)
		{
			$order === 0 => 'both builds have the same version and commit time and different files',
			$order !== null => 'this build is older',
			self::ParseVersion($this->Version) === null => 'version "' . $this->Version . '" cannot be ordered',
			self::ParseVersion($recorded->Version) === null => 'the recorded version "' . $recorded->Version . '" cannot be ordered',
			default => 'the versions are equal and at least one of the two builds has no commit time'
		};

		return $reason . ' (this build: ' . $this . '; the database: ' . $recorded . ')';
	}

	public function __toString(): string
	{
		return $this->Version
			. ($this->CommitTime === null ? ', no commit time' : ', committed ' . gmdate('Y-m-d\TH:i:s\Z', $this->CommitTime))
			. ($this->Revision === null ? '' : ', revision ' . substr($this->Revision, 0, 12));
	}
}
