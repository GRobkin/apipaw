<?php

declare(strict_types=1);

namespace PawLife\Notifications;

interface InactivityReminderStore extends ReminderStore
{
    /** El cursor excluye el ID indicado y requiere orden por __name__. */
    public function queryDocuments(string $collection, array $filters, ?string $orderBy = null, ?int $limit = null, ?string $afterId = null): array;
}
