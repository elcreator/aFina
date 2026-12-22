<?php

namespace Elcreator\aFina\Profiles;

/**
 * Who approved a version of a profile. An accountant approves in aFina with their own manager account; the owner can
 * record an approval given elsewhere, with the name, the day and where it is written down. Names are personal data:
 * manager pages only.
 */
final readonly class ProfileApprover
{
    public const ACCOUNTANT = 'accountant';
    public const OWNER = 'owner';

    /**
     * @param string $source ACCOUNTANT or OWNER (recorded by the owner)
     * @param string $name as the person agreed to be named
     * @param string $approvedOn Y-m-d, the day they approved it
     * @param ?int $userId the manager account of an accountant who approved in aFina
     * @param ?string $evidence where an approval given elsewhere is written down: a letter, an email, a file; required for OWNER
     */
    public function __construct(
        public string $source,
        public string $name,
        public string $approvedOn,
        public ?int $userId = null,
        public ?string $evidence = null,
    ) {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $approvedOn);

        if (!in_array($source, [self::ACCOUNTANT, self::OWNER], true) || trim($name) === '' || mb_strlen($name) > 191
            || $date === false || $date->format('Y-m-d') !== $approvedOn || mb_strlen((string) $evidence) > 500
            || ($source === self::ACCOUNTANT && ($userId ?? 0) <= 0) || ($source === self::OWNER && trim((string) $evidence) === '')) {
            throw new ProfileException(ProfileException::INVALID, 'An approval names who approved (an accountant with their manager account, or recorded by the owner with where it is written down), the day as 2027-01-31 and at most 500 characters of evidence.');
        }
    }
}
