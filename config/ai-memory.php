<?php

return [
    'enabled' => filter_var(env('AI_MEMORY_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'max_items' => max(1, (int) env('AI_MEMORY_MAX_ITEMS', 50)),
    'max_item_length' => max(1, (int) env('AI_MEMORY_MAX_ITEM_LENGTH', 500)),
];
