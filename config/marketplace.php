<?php

return [
    'return_window_days' => (int) env('MARKETPLACE_RETURN_WINDOW_DAYS', 7),
    'allow_change_of_mind_returns' => (bool) env('MARKETPLACE_CHANGE_OF_MIND_RETURNS', false),
];