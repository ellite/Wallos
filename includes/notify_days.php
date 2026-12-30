<?php
/** Normalize a JSON integer list. Historical stored single days may exceed the UI limit. */
function notificationDaysDecode($value, ?int $limit = null): array
{
    $days = is_string($value) ? json_decode($value) : $value;
    if (!is_array($days) || array_values($days) !== $days || !$days) {
        throw new InvalidArgumentException('notify_days_list must be a nonempty JSON array');
    }
    foreach ($days as $day) {
        if (!is_int($day) || $day < -1 || ($limit !== null && $day > $limit) || ($day === -1 && count($days) !== 1)) {
            throw new InvalidArgumentException('notification days must be nonnegative integers, or -1 alone');
        }
    }
    if (count(array_unique($days)) !== count($days)) {
        throw new InvalidArgumentException('notification days must be unique');
    }
    sort($days, SORT_NUMERIC);
    return $days;
}

/** Read storage, also accepting legacy rows during conversion. Null used the global fallback. */
function notificationDaysStored(array $row): array
{
    if (isset($row['notify_days_list'])) {
        return notificationDaysDecode($row['notify_days_list']);
    }
    $value = $row['notify_days_before'] ?? -1;
    if (is_string($value) && substr(ltrim($value), 0, 1) === '[') {
        return notificationDaysDecode($value);
    }
    if (!(is_int($value) || (is_string($value) && preg_match('/^(?:-1|0|[1-9][0-9]*)$/D', $value) && (string)(int)$value === $value)) || $value < -1) {
        throw new InvalidArgumentException('Invalid stored notify_days_before');
    }
    return [(int)$value];
}

/** Public input precedence: array wins, explicit scalar resets, omission preserves. */
function notificationDaysInput(array $input, ?array $existing = null): array
{
    if (array_key_exists('notify_days_list', $input) && $input['notify_days_list'] !== null) {
        $days = notificationDaysDecode($input['notify_days_list'], 180);
    } elseif (array_key_exists('notify_days_before', $input)) {
        $value = $input['notify_days_before'];
        if (!(is_int($value) || (is_string($value) && preg_match('/^(?:-1|0|[1-9][0-9]*)$/D', $value))) || $value < -1 || $value > 180) {
            throw new InvalidArgumentException('notify_days_before must be an integer from -1 to 180');
        }
        $days = [(int)$value];
    } else {
        $days = notificationDaysStored($existing ?? []);
    }
    return [$days[0], count($days) > 1 ? json_encode($days) : null];
}

function notificationDaysStorage(array $input, ?array $existing = null): string
{
    [$scalar, $list] = notificationDaysInput($input, $existing);
    return $list ?? json_encode([$scalar]);
}

function notificationDaysPublic(array $row): array
{
    $days = notificationDaysStored($row);
    $row['notify_days_before'] = $days[0];
    $row['notify_days_list'] = count($days) > 1 ? $days : null;
    return $row;
}

function notificationDaysList(?string $json): ?array
{
    if ($json === null) return null;
    $days = notificationDaysDecode($json);
    return count($days) > 1 ? $days : null;
}

function notificationDaysEffective(array $subscription, int $default): array
{
    $days = notificationDaysStored($subscription);
    return $days === [-1] ? [$default] : $days;
}

function notificationDaysUntil(DateTimeInterface $today, string $due): int
{
    $start = new DateTimeImmutable($today->format('Y-m-d'), $today->getTimezone());
    $end = new DateTimeImmutable($due, $today->getTimezone());
    return (int) $start->diff($end->setTime(0, 0))->format('%r%a');
}
