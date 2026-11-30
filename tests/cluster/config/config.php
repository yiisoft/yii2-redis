<?php

declare(strict_types=1);

return [
    'parameters' => [
        'tcp://redis-cluster-1:6379',
        'tcp://redis-cluster-2:6379',
        'tcp://redis-cluster-3:6379',
    ],
    'options' => [
        'cluster' => 'redis',
        'prefix' => 'app:',
    ],
];
