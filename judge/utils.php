<?php
// judge/utils.php - Các hàm tiện ích logic độc lập (không gọi CSDL, không session)

function an_duong_dan($s) {
    return preg_replace('~(?:[A-Za-z]:)?[\\\\/][^\s"\']*?(?:judge|run)_\w+[\\\\/]~', '', (string)$s);
}

function judge_tom_tat(array $statuses) {
    $dem = array_count_values($statuses);
    $parts = [];
    foreach (['AC', 'WA', 'TLE', 'RE', 'CE', 'MLE', 'OLE'] as $k) {
        if (!empty($dem[$k])) $parts[] = "$k {$dem[$k]}";
    }
    return implode(' · ', $parts);
}

function outputs_match($actual, $expected) {
    $norm = function ($s) {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $s));
        $lines = array_map('rtrim', $lines);
        while (count($lines) && end($lines) === '') array_pop($lines);
        return implode("\n", $lines);
    };
    
    $act_str = $norm($actual);
    $exp_str = $norm($expected);
    
    if ($act_str === $exp_str) return true;

    $act_tokens = preg_split('/\s+/', trim($act_str));
    $exp_tokens = preg_split('/\s+/', trim($exp_str));
    
    if (count($act_tokens) !== count($exp_tokens)) return false;

    for ($i = 0; $i < count($exp_tokens); $i++) {
        $a = $act_tokens[$i];
        $e = $exp_tokens[$i];
        
        if ($a === $e) continue;
        
        if (is_numeric($a) && is_numeric($e)) {
            if (abs((float)$a - (float)$e) <= 1e-5) continue;
        }
        return false;
    }
    return true;
}