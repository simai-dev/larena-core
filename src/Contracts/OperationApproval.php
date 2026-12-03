<?php

declare(strict_types=1);

namespace Larena\Core\Contracts;

use InvalidArgumentException;

/**
 * An approval of one previously proposed change.
 *
 * It carries no payload of its own: the digest is recomputed from the input the
 * execution is actually given, so an approval cannot be replayed against a
 * different change. Nothing is persisted, which is why the path survives a
 * restart without a table.
 *
 * The person who approves may say why (D-4): `reason` is optional, up to
 * REASON_MAX characters after trimming, no control character but a line break;
 * empty means no reason. It is read by reason() when the approved change is
 * executed, which refuses an invalid one before anything runs, and goes into
 * the Audit event of the operation as `reason`.
 */
final readonly class OperationApproval
{
    public const DIGEST_PATTERN = '/^sha256:[0-9a-f]{64}$/';

    /** The same bound as a Storage change reason (VersionedStorage::CHANGE_REASON_MAX). */
    public const REASON_MAX = 500;

    public function __construct(
        public string $operation,
        public string $proposalDigest,
        public string $approvedBy,
        public ?string $reason = null,
    ) {
        if (trim($this->operation) === '') {
            throw new InvalidArgumentException('Operation approval must name an operation.');
        }

        if (preg_match(self::DIGEST_PATTERN, $this->proposalDigest) !== 1) {
            throw new InvalidArgumentException('Operation approval digest must be a sha256 digest.');
        }

        if (trim($this->approvedBy) === '') {
            throw new InvalidArgumentException('Operation approval must name an approver.');
        }
    }

    /**
     * Why the change was approved, as the person gave it: trimmed, line breaks
     * as \n; null when none was given or it is empty.
     *
     * @throws InvalidArgumentException approval_reason_invalid: longer than
     *     REASON_MAX, not UTF-8, or a control character other than a line break
     */
    public function reason(): ?string
    {
        if ($this->reason === null) {
            return null;
        }

        $reason = trim(str_replace(["\r\n", "\r"], "\n", $this->reason));
        if ($reason === '') {
            return null;
        }

        if (preg_match('//u', $reason) !== 1
            || mb_strlen($reason, 'UTF-8') > self::REASON_MAX
            || preg_match('/[^\P{Cc}\n]/u', $reason) === 1) {
            throw new InvalidArgumentException('approval_reason_invalid');
        }

        return $reason;
    }
}
