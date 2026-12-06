<?php
/*
 * Стеклотрейд — запасной подбор ответа (план Б), когда основной помощник не отвечает.
 * Собрано tools/plan-b/build.mjs из базы ответов и calculator.json сайта — руками не править.
 * Чистый PHP 5.6: без внешних API, без mbstring-зависимости (есть — используем, нет — своя замена).
 * Вход: текст клиента. Выход: готовый ответ (строка).
 */

function stz_lower($s)
{
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($s, 'UTF-8');
    }
    static $up = null, $lo = null;
    if ($up === null) {
        $up = preg_split('//u', 'АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ', -1, PREG_SPLIT_NO_EMPTY);
        $lo = preg_split('//u', 'абвгдеёжзийклмнопрстуфхцчшщъыьэюя', -1, PREG_SPLIT_NO_EMPTY);
    }
    return strtr(str_replace($up, $lo, $s), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
}

function stz_len($s)
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen(utf8_decode($s));
}

/* Текст → слова: нижний регистр, ё→е, латиница-двойник → кириллица, цифры отделены от букв. */
function stz_words($s)
{
    $s = stz_lower($s);
    $s = str_replace(array('ё', '×', '*'), array('е', ' x ', ' x '), $s);
    // «4мм», «6мм.» → «4 мм»; «10х20» оставляем разбору размеров ниже
    $s = preg_replace('/(\d)([a-zа-я])/u', '$1 $2', $s);
    $s = preg_replace('/([a-zа-я])(\d)/u', '$1 $2', $s);
    $s = preg_replace('/(\d),(\d)/u', '$1.$2', $s);
    $s = preg_replace('/[^a-zа-я0-9. ]/u', ' ', $s);
    $s = preg_replace('/(?<!\d)\.|\.(?!\d)/u', ' ', $s);
    $w = preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY);
    return $w ? $w : array();
}

/* Грубая основа русского слова: срезаем окончание, основа не короче 3 букв. */
function stz_stem($w)
{
    if (preg_match('/^[0-9.]+$/', $w) || stz_len($w) <= 3) {
        return $w;
    }
    static $ends = array(
        'иями', 'ями', 'ами', 'иях', 'ого', 'его', 'ому', 'ему', 'ыми', 'ими', 'ешь', 'ете', 'ите', 'ает', 'яет', 'ует',
        'ют', 'ят', 'ут', 'ат', 'ых', 'их', 'ой', 'ей', 'ий', 'ый', 'ая', 'яя', 'ое', 'ее', 'ые', 'ие', 'ую', 'юю',
        'ом', 'ем', 'ам', 'ям', 'ах', 'ях', 'ов', 'ев', 'ия', 'ии', 'ию', 'ть', 'ти', 'ся', 'сь',
        'а', 'я', 'о', 'е', 'ы', 'и', 'у', 'ю', 'ь', 'й'
    );
    $changed = true;
    $guard = 0;
    while ($changed && $guard < 2) {
        $changed = false;
        $guard++;
        foreach ($ends as $e) {
            $el = strlen($e);
            if (strlen($w) > $el && substr($w, -$el) === $e && stz_len(substr($w, 0, -$el)) >= 3) {
                $w = substr($w, 0, -$el);
                $changed = true;
                break;
            }
        }
    }
    return $w;
}

/* Расстояние Левенштейна по буквам (кириллица в 1 байт через cp1251). */
function stz_dist($a, $b)
{
    if (function_exists('iconv')) {
        $a1 = @iconv('UTF-8', 'CP1251//IGNORE', $a);
        $b1 = @iconv('UTF-8', 'CP1251//IGNORE', $b);
        if ($a1 !== false && $b1 !== false) {
            return levenshtein($a1, $b1);
        }
    }
    return levenshtein($a, $b);
}

/* Подготовка сообщения: основы слов + синонимы приведены к главному слову. */
function stz_prep($msg, $syn)
{
    $out = array();
    foreach (stz_words($msg) as $w) {
        $st = stz_stem($w);
        if (!isset($syn[$st]) && stz_len($st) >= 7) {
            foreach ($syn as $sk => $sv) {
                if (stz_len($sk) >= 7 && abs(stz_len($sk) - stz_len($st)) <= 1 && stz_dist($sk, $st) <= 1) {
                    $st = $sk;
                    break;
                }
            }
        }
        if (isset($syn[$st])) {
            foreach (explode(' ', $syn[$st]) as $c) {
                $out[] = $c;
            }
        } else {
            $out[] = $st;
        }
    }
    return $out;
}

/* Совпадение основы ключа с основой слова клиента: 2 — точно/по началу, 1 — с опечаткой, 0 — нет. */
function stz_hit($k, $tok)
{
    if ($k === $tok) {
        return 2;
    }
    static $exact = array('скольк' => 1, 'стольк' => 1, 'тольк' => 1, 'сколько' => 1, 'столько' => 1, 'только' => 1);
    if (isset($exact[$tok])) {
        return 0;
    }
    $kl = stz_len($k);
    $tl = stz_len($tok);
    if ($kl >= 4 && $tl - $kl <= 3 && strpos($tok, $k) === 0) {
        return 2;
    }
    // опечатка: основы от 6 букв; у пятибуквенных первые три буквы должны совпасть (стекл/стекол, но не указан/казань)
    $f3 = function_exists('mb_substr') ? (mb_substr($k, 0, 3, 'UTF-8') === mb_substr($tok, 0, 3, 'UTF-8')) : (substr($k, 0, 6) === substr($tok, 0, 6));
    if ($kl >= 5 && $tl >= 5 && ($kl >= 6 || $f3) && abs($kl - $tl) <= 2) {
        $lim = $kl >= 8 ? 2 : 1;
        if (stz_dist($k, $tok) <= $lim) {
            return 1;
        }
    }
    return 0;
}

/* Сколько стоит ключ (фраза из основ) в этом сообщении. Фраза — все слова есть; вес растёт с длиной. */
function stz_keyscore($kstems, $toks)
{
    $sum = 0;
    foreach ($kstems as $k) {
        $best = 0;
        foreach ($toks as $t) {
            $h = stz_hit($k, $t);
            if ($h > $best) {
                $best = $h;
                if ($h === 2) {
                    break;
                }
            }
        }
        if ($best === 0) {
            return 0;
        }
        $sum += $best;
    }
    $n = count($kstems);
    return ($sum / (2 * $n)) * ($n > 1 ? 1 + 0.5 * ($n - 1) : 1);
}

/* Шаблон цены: материал + толщина (+ размер) → ориентир «от» за м² и ссылка на калькулятор. */
function stz_price($msg, $toks, $base, $syn)
{
    if (empty($base['materials'])) {
        return null;
    }
    $low = stz_lower($msg);
    $th = null;
    if (preg_match('/(\d{1,2}(?:[.,]\d)?)\s*(?:мм|mm|ми?л+имет)/u', $low, $m)) {
        $th = (float)str_replace(',', '.', $m[1]);
    }
    $w = $h = null;
    if (preg_match('/(\d{2,4})\s*(?:x|х|\*|×|на)\s*(\d{2,4})/u', $low, $m)) {
        $w = (int)$m[1];
        $h = (int)$m[2];
        if (preg_match('/(\d{2,4})\s*(?:x|х|\*|×|на)\s*(\d{2,4})\s*(?:см|cm)/u', $low)) {
            $w *= 10;
            $h *= 10;
        }
    }
    // какой материал: лучший по ключам вида
    $pick = null;
    $pickScore = 0;
    foreach ($base['materials'] as $mat) {
        $s = 0;
        foreach ($mat['k'] as $kk) {
            $s += stz_keyscore(stz_key($kk, $syn), $toks);
        }
        if ($s <= 0) {
            continue;
        }
        if ($th !== null && isset($mat['t']) && abs($mat['t'] - $th) < 0.01) {
            $s += 1;
        }
        if ($s > $pickScore) {
            $pickScore = $s;
            $pick = $mat;
        }
    }
    $askPrice = false;
    foreach ($base['price_words'] as $pw) {
        if (stz_keyscore(stz_key($pw, $syn), $toks) > 0) {
            $askPrice = true;
            break;
        }
    }
    $temper = false;
    foreach ($base['temper_words'] as $tw) {
        if (stz_keyscore(stz_key($tw, $syn), $toks) > 0) {
            $temper = true;
            break;
        }
    }
    // вид не назван, но есть толщина или закалка («закалённое 6 мм 400 на 900») — считаем по прозрачному стеклу
    if ($pick === null && ($th !== null || $temper)) {
        foreach ($base['materials'] as $mat) {
            if ($mat['g'] === 'prozr' && ($pick === null || ($th !== null && isset($mat['t']) && abs($mat['t'] - $th) < 0.01))) {
                $pick = $mat;
            }
        }
    }
    if ($pick === null || !($askPrice || ($w && $h && ($th !== null || $temper)))) {
        return null;
    }
    // товара нет в калькуляторе (стеклопакет, крашеное…) — ориентир по листу стекла ввёл бы в заблуждение
    if (!empty($base['price_block'])) {
        foreach ($base['price_block'] as $pb) {
            if (stz_keyscore(stz_key($pb, $syn), $toks) > 0) {
                return null;
            }
        }
    }
    // толщину назвали, а такой у материала нет — подбираем ближайшую строку того же вида
    if ($th !== null && isset($pick['t']) && abs($pick['t'] - $th) >= 0.01) {
        foreach ($base['materials'] as $mat) {
            if ($mat['g'] === $pick['g'] && isset($mat['t']) && abs($mat['t'] - $th) < 0.01) {
                $pick = $mat;
                break;
            }
        }
    }
    $r = sprintf($base['tpl']['price'], $pick['l'], number_format($pick['p'], 0, ',', ' '));
    if ($temper) {
        if (empty($pick['z'])) {
            $r .= ' ' . $base['tpl']['no_temper'];
        } else {
            $r .= ' ' . sprintf($base['tpl']['temper'], number_format($pick['z'], 0, ',', ' '));
            if ($w && $h) {
                $s1 = min($w, $h);
                $l1 = max($w, $h);
                $cf = $base['temper'];
                $ratio = (isset($pick['t']) && $pick['t'] >= $cf['thick_from']) ? $cf['ratio_thick'] : $cf['ratio_thin'];
                if ($s1 < $cf['min'] || $l1 < $cf['min_long'] || $l1 > $cf['max'] || $s1 > $cf['short_max'] || $l1 > $s1 * $ratio) {
                    $r .= ' ' . sprintf($base['tpl']['temper_limits'], $cf['min'], $cf['min_long'], $cf['max'], $cf['short_max'], $ratio);
                }
            }
        }
    }
    if ($w && $h) {
        $r .= ' ' . sprintf($base['tpl']['size'], $w, $h, number_format($w * $h / 1e6, 2, ',', ''));
    }
    return array($r . ' ' . $base['tpl']['price_tail'], $askPrice && ($th !== null || ($w && $h)));
}

/* Ключ из базы → массив основ (с синонимами), как у сообщения клиента. */
function stz_key($k, $syn)
{
    return stz_prep($k, $syn);
}

/* База: синонимы «вариант → главное слово» переводим в основы один раз. */
function stz_load($file)
{
    $raw = @file_get_contents($file);
    $base = $raw === false ? null : json_decode($raw, true);
    if (!is_array($base) || empty($base['items'])) {
        return null;
    }
    $syn = array();
    if (!empty($base['syn'])) {
        foreach ($base['syn'] as $main => $vars) {
            $ms = array();
            foreach (stz_words($main) as $w) {
                $ms[] = stz_stem($w);
            }
            foreach ($vars as $v) {
                $vw = stz_words($v);
                if (count($vw) === 1) {
                    $syn[stz_stem($vw[0])] = implode(' ', $ms);
                }
            }
        }
    }
    $base['syn'] = $syn;
    return $base;
}

/* Главная: лучший ответ (и второй, если в вопросе две темы). */
function stz_answer($msg, $file)
{
    $base = stz_load($file);
    if ($base === null) {
        return 'Спасибо за вопрос! В рамках чата ответить на него затруднительно — пришлите, пожалуйста, заявку через форму на сайте или на info@steklotrade.com, менеджер ответит. Телефоны: +7 (495) 585-47-20, +7 (999) 912-47-20 (пн–чт 9:00–17:00, пт 9:00–16:00).';
    }
    $syn = $base['syn'];
    $toks = stz_prep($msg, $syn);
    if (!$toks) {
        return $base['default'];
    }
    $scored = array();
    foreach ($base['items'] as $i => $it) {
        $s = 0;
        $seen = array();
        foreach ($it['k'] as $k) {
            $ks = stz_key($k, $syn);
            $sig = implode(' ', $ks);
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = 1;
            $s += stz_keyscore($ks, $toks);
        }
        if ($s > 0 && !empty($it['not'])) {
            foreach ($it['not'] as $k) {
                if (stz_keyscore(stz_key($k, $syn), $toks) > 0) {
                    $s = 0;
                    break;
                }
            }
        }
        if ($s > 0 && !empty($it['need'])) {
            $ok = false;
            foreach ($it['need'] as $k) {
                if (stz_keyscore(stz_key($k, $syn), $toks) > 0) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                $s = 0;
            }
        }
        if ($s > 0) {
            $s += isset($it['w']) ? $it['w'] : 0;
            $scored[] = array($s, $i);
        }
    }
    $items = $base['items'];
    usort($scored, function ($a, $b) use ($items) {
        if ($a[0] == $b[0]) {
            $sa = empty($items[$a[1]]['solo']) ? 0 : 1;
            $sb = empty($items[$b[1]]['solo']) ? 0 : 1;
            return $sa !== $sb ? $sa - $sb : $a[1] - $b[1];
        }
        return $a[0] < $b[0] ? 1 : -1;
    });
    $min = isset($base['min_score']) ? $base['min_score'] : 0.9;
    $pr = stz_price($msg, $toks, $base, $syn);
    $price = $pr === null ? null : $pr[0];
    // есть дело кроме приветствия — приветствие не отвечаем
    $hasDeal = false;
    foreach ($scored as $row) {
        if ($row[0] >= $min && empty($items[$row[1]]['solo'])) {
            $hasDeal = true;
            break;
        }
    }
    $picked = array();
    $lead = 0;
    $leadW = 0;
    foreach ($scored as $row) {
        if (count($picked) >= 2 || $row[0] < $min) {
            break;
        }
        $it = $items[$row[1]];
        if ($price !== null && !empty($it['price'])) {
            continue; // общий ответ про цены не нужен — ориентир уже дан
        }
        if ($picked && !empty($it['price']) && strpos($picked[0], '₽') !== false) {
            continue; // первый ответ уже с ценой — общий «цена зависит от…» лишний
        }
        if (!empty($it['solo']) && ($hasDeal || $price !== null)) {
            continue; // приветствие и спасибо не пристёгиваем к делу
        }
        if ($picked && $row[0] < $lead * 0.6) {
            break; // вторая тема слабая — не шумим
        }
        if (!$picked) {
            $lead = $row[0];
            $leadW = isset($it['w']) ? $it['w'] : 0; // узкая тема (вес ≥ 1) идёт первой, ориентир за ней
        }
        $picked[] = $it['r'];
    }
    $parts = array();
    if ($price !== null) {
        // спросили цену и назвали толщину или размер — ориентир первым; иначе сначала ответ по теме, за ним ориентир
        if (!$picked) {
            $parts = array($price);
        } elseif ($pr[1] && $leadW < 1) {
            $parts = array($price, $picked[0]);
        } else {
            $parts = array($picked[0], $price);
        }
    } else {
        $parts = $picked;
    }
    return $parts ? implode("\n\n", $parts) : $base['default'];
}
