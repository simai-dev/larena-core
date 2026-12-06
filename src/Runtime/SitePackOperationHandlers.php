<?php

declare(strict_types=1);

namespace Larena\Core\Runtime;

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationHandler;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Core\SitePack\SitePackArchiveReader;
use Larena\Core\SitePack\SitePackEnvelope;
use Larena\Core\SitePack\SitePackLimits;
use Larena\Core\SitePack\SitePackRejected;

/**
 * The SitePack checks as operations (the owner's decision 2026-12-06, П-12): reading a SitePack's manifest and catalog
 * (`core.sitepack.validate`, SitePackEnvelope::parse — the format, the limits, the package identity against the
 * catalog) and reading every artifact of an archive with its SHA-256 and size (`core.sitepack.verify_integrity`,
 * SitePackArchiveReader). Both only read. An archive is named by its path inside the site's SitePack folder
 * (larena-core.sitepack.directory); a path that leaves it is refused, so an operation never reads another file.
 */
final readonly class SitePackOperationHandlers implements OperationHandler
{
    public const VALIDATE = 'core.sitepack.validate';
    public const VERIFY = 'core.sitepack.verify_integrity';

    public function __construct(private SitePackLimits $limits, private string $directory)
    {
    }

    /**
     * @return array<string, OperationDescriptor>
     */
    public static function descriptors(): array
    {
        $indexed = [];
        foreach ([self::VALIDATE, self::VERIFY] as $name) {
            $indexed[$name] = new OperationDescriptor(
                name: $name,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'core.solution.read',
                riskClass: OperationRiskClass::Read,
                reversible: true,
            );
        }

        return $indexed;
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(OperationDescriptor $descriptor, OperationContext $context): array
    {
        return match ($descriptor->name) {
            self::VALIDATE => $this->validate($context),
            self::VERIFY => $this->verify($context),
            default => throw new SitePackRejected('unknown_operation', sprintf('Operation "%s" is not a SitePack operation.', $descriptor->name)),
        };
    }

    /** @return array<string, mixed> */
    private function validate(OperationContext $context): array
    {
        $manifest = $context->metadata['manifest_json'] ?? null;
        $catalog = $context->metadata['catalog_json'] ?? null;
        if (!is_string($manifest) || !is_string($catalog)) {
            throw new SitePackRejected('invalid_input', 'core.sitepack.validate requires "manifest_json" and "catalog_json".');
        }

        return self::summary(SitePackEnvelope::parse($manifest, $catalog, $this->limits));
    }

    /** @return array<string, mixed> */
    private function verify(OperationContext $context): array
    {
        $path = $this->archivePath($context->metadata['archive'] ?? null);
        $reader = SitePackArchiveReader::open($path, $this->limits);
        $bytes = 0;
        try {
            $catalog = $reader->catalog();
            foreach ($catalog as $entry) {
                // Streaming an artifact to its end checks its SHA-256 and size against the catalog.
                foreach ($reader->stream($entry->path) as $chunk) {
                    $bytes += strlen($chunk);
                }
            }
            $packageId = (string) ($reader->manifest()['package']['id'] ?? '');
        } finally {
            $reader->close();
        }

        return ['intact' => true, 'package_id' => $packageId, 'artifacts' => count($catalog), 'bytes' => $bytes];
    }

    /** The archive's real path inside the SitePack folder; anything else is refused. */
    private function archivePath(mixed $archive): string
    {
        if (!is_string($archive) || preg_match('#\A(?!/)(?:[A-Za-z0-9_.-]+/){0,8}[A-Za-z0-9_.-]{1,190}\.(?:zip|sitepack)\z#D', $archive) !== 1 || str_contains($archive, '..')) {
            throw new SitePackRejected('invalid_input', 'core.sitepack.verify_integrity requires "archive": a .zip or .sitepack path inside the SitePack folder.');
        }
        $base = realpath($this->directory);
        $path = $base === false ? false : realpath($base.'/'.$archive);
        if ($base === false || $path === false || !str_starts_with($path, $base.DIRECTORY_SEPARATOR) || !is_file($path)) {
            throw new SitePackRejected('sitepack_archive_unknown', 'There is no such archive in the SitePack folder.');
        }

        return $path;
    }

    /** @return array<string, mixed> */
    private static function summary(SitePackEnvelope $envelope): array
    {
        return [
            'valid' => true,
            'spec_version' => SitePackEnvelope::SPEC_VERSION,
            'package_id' => $envelope->packageId,
            'created_at' => $envelope->createdAt,
            'profiles' => $envelope->profiles,
            'artifacts' => count($envelope->entries),
        ];
    }
}
