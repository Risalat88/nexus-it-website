<?php

return [

    // base64 of 32 random bytes. Keep a copy OFF the server, or the backups cannot be restored.
    'key' => env('BACKUP_ENCRYPTION_KEY'),

    // MariaDB 11.4 ships mariadb-dump; many cPanel hosts also keep mysqldump.
    'dump_binary' => env('BACKUP_DUMP_BINARY', 'mysqldump'),

    'keep' => (int) env('BACKUP_KEEP', 7),

    // Off-site copy of each verified .enc file: a filesystems.php disk (s3 for AWS S3 or Backblaze B2). Empty = local only.
    'offsite_disk' => env('BACKUP_OFFSITE_DISK'),

    'path' => storage_path('app/private/backups'),

];
