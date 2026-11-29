<?php

namespace App\Domain\Lms\Connectors\Support;

use App\Models\Lms\LmsPlatform;
use App\Models\User;

/**
 * What every connector sends for a user: the stable external id (`{prefix}U{user id}`),
 * the email used to adopt an account that already exists on the platform (the latest
 * institutional email of a student, otherwise the sign-in email), a username and the
 * romanized name.
 */
final readonly class UserProfile
{
    public function __construct(
        public string $externalId,
        public string $email,
        public string $username,
        public string $givenName,
        public string $familyName,
    ) {}

    public static function of(LmsPlatform $platform, User $user): self
    {
        $user->loadMissing('person.studentRecords');
        $person = $user->person;
        $externalId = PlatformOptions::idPrefix($platform).'U'.$user->id;

        if ($person !== null) {
            $email = $person->studentRecords->first(fn ($record) => filled($record->institutional_email))->institutional_email ?? $user->email;
            $given = trim((string) $person->given_name);
            $family = trim($person->family_name);
        } else {
            $email = $user->email;
            $parts = preg_split('/\s+/', trim($user->displayName()), 2) ?: [];
            $given = $parts[0] ?? '';
            $family = $parts[1] ?? '';
        }

        $email = mb_strtolower(trim((string) $email));

        return new self(
            externalId: $externalId,
            email: $email,
            username: PlatformOptions::option($platform, 'username', 'email') === 'external_id' ? mb_strtolower($externalId) : $email,
            // Every platform requires both names; a single-name person repeats it.
            givenName: $given !== '' ? $given : ($family !== '' ? $family : $email),
            familyName: $family !== '' ? $family : ($given !== '' ? $given : $email),
        );
    }
}
