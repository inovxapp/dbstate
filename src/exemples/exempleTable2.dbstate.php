<?php

// 1 - TABLE NAME
$TableName = "tests";

// 2 - DESIRED STATE
$DesiredTableState = [
    'id' => 'id',
    'name' => ['string' => 255],
    'email' => ['string' => 255, 'unique'],
];
