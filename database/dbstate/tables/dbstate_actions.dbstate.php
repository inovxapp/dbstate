<?php

// 1 - TABLE NAME
$TableName = "dbstate_actions";

// 2 - DESIRED STATE
$DesiredTableState = [
    'id' => 'id',
    'action_uid' => ['string' => 191, 'unique'],
    'name' => ['string' => 191, 'nullable'],
    'applied_at' => ['timestamp', 'nullable'],
];
