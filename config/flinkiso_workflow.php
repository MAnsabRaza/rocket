<?php

/** M11 9.5 lifecycle matrix. WorkflowService consumes this table as the transition authority. */
return [
    'transitions' => [
        'submit' => ['from' => ['draft'], 'to' => 'submitted', 'permission' => 'admin_iso_records_submit', 'event' => 'submitted'],
        'review' => ['from' => ['submitted'], 'to' => 'reviewed', 'permission' => 'admin_iso_records_review', 'event' => 'reviewed'],
        'approve' => ['from' => ['reviewed'], 'to' => 'approved', 'permission' => 'admin_iso_records_approve', 'event' => 'approved'],
        'publish' => ['from' => ['approved'], 'to' => 'published', 'permission' => 'admin_iso_records_publish', 'event' => 'published'],
        'archive' => ['from' => ['published'], 'to' => 'archived', 'permission' => 'admin_iso_records_publish', 'event' => 'archived'],
        'return' => ['from' => ['submitted', 'reviewed', 'approved'], 'to' => 'returned', 'permission' => null, 'event' => 'returned'],
    ],
];
