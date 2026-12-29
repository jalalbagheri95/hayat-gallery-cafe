<?php

declare(strict_types=1);

namespace Hayat\Core\Database;

final class DatabaseCompatibility
{
    /** @param array<string, mixed> $requirements @return list<string> */
    public static function reasons(string $engine, string $version, array $requirements): array
    {
        $minimum = match ($engine) {
            'mariadb' => $requirements['min_mariadb'] ?? null,
            'mysql' => $requirements['min_mysql'] ?? null,
            default => null,
        };

        if (!is_string($minimum)) {
            return [$engine === 'mysql'
                ? 'این Release حداقل نسخه موردنیاز MySQL را اعلام نکرده و سازگاری آن با MySQL تأیید نشده است.'
                : 'نوع دیتابیس فعلی توسط این Release پشتیبانی نمی‌شود.'];
        }
        if (version_compare($version, $minimum, '<')) {
            return [$engine === 'mysql'
                ? 'نسخه MySQL هاست پایین‌تر از حداقل موردنیاز Release است.'
                : 'نسخه MariaDB هاست پایین‌تر از حداقل موردنیاز Release است.'];
        }

        return [];
    }
}
