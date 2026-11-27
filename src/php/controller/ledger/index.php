<?php

use OranFry\ContextVariableSets\ContextVariableSet;
use OranFry\Ledger\Config;
use OranFry\Ledger\ContextVariableSets\Showas;
use OranFry\Ledger\FieldFilters;
use OranFry\Obex\Obex;

$baseUrl = implode('', EATENS);

$ledger = Config::load(
    $viewdata,
    defined('LEDGER_CONFIG') ? LEDGER_CONFIG : null,
);

$ledger->init($viewdata);

foreach (($variables = $ledger->variables()) as $variable) {
    ContextVariableSet::put($variable->prefix, $variable);
}

// foreach ($linetypes as $linetype) {
//     foreach ($linetype->find_incoming_links(AUTH_TOKEN) as $incoming) {
//         $parentaliasshort = $incoming->parent_link . '_' . $incoming->parent_linetype;

//         $field = (object) ['name' => $parentaliasshort];
//         $value = @$line->{$parentaliasshort} ?: @$_GET[$field->name] ?: @$field->default;

//         $options = [];
//         if (@$line->{$parentaliasshort}) {
//             $options[] = $line->{$parentaliasshort};
//         }
//     }
// }

$fields = $ledger->fields();
$generic_builder = array_map(fn () => [], array_flip(Obex::map($fields, fn ($field) => FieldFilters::bareFieldName($field->name))));
$_opening = (object) [];
$summaries = [];
$graphfields = [];

$opening = $ledger->opening();

// scan and prepare field summaries

foreach ($fields as $field) {
    if (!$field->summary ??= []) {
        continue;
    }

    // expand 'max' to [{scheme:max}]

    if (is_string($field->summary)) {
        $field->summary = [$field->summary];
    }

    // expand ['max', 'min'] to [{scheme:max},{scheme:min}]

    foreach ($field->summary as $i => $item) {
        if (is_string($item)) {
            $field->summary[$i] = $item = (object) [
                'scheme' => $item,
            ];
        }

        $item->scheme ??= 'last';
        $item->identifier ??= $item->scheme;
        $item->alias = $field->name . (count($field->summary) > 1 ? ' (' . $item->identifier . ')' : null);

        $graphfields[] = $graphfield = (object) [
            'alias' => $item->alias,
            'color' => $item->color ?? $field->color ?? null,
            'guides' => $item->guides ?? $field->guides ?? null,
            'max' => $item->max ?? $field->max ?? null,
            'min' => $item->min ?? $field->min ?? null,
            'name' => $field->name,
            'nearest' => $item->nearest ?? $field->nearest ?? null,
            'scheme' => $item->scheme,
            'unit' => $item->unit ?? $field->unit ?? null,
        ];

        switch ($item->scheme) {
            case 'sum':
                if (empty($summaries['initial'])) {
                    $summaries['initial'] = (object) [];
                }

                $_opening->{$field->name} = $summaries['initial']->{$field->name} = $opening;
                break;
            case 'groupsum':
            case 'average':
            case 'first':
            case 'last':
            case 'max':
            case 'min':
                $graphfield->bridge = false;
        }
    }
}

$groupingInfo = $ledger->groupingInfo();
$lines = $ledger->lines();

$groupings = array_values(array_unique($groupingInfo->groupings ?? []));

// fill gaps with null and build the generic

foreach ($lines ?? [] as $line) {
    foreach ($fields as $field) {
        $fieldName = FieldFilters::bareFieldName($field->name);
        $line->$fieldName ??= null;

        if (count($generic_builder[$fieldName]) < 2 && !in_array($line->$fieldName, $generic_builder[$fieldName])) {
            $generic_builder[$fieldName][] = $line->$fieldName;
        }
    }
}

// group lines

foreach ($lines ?? [] as $line) {
    $grouping = $ledger->lineGrouping($line);

    // either build group list dynamically, or check against static list

    if (!in_array($grouping, $groupings)) {
        if ($groupingInfo->groupings ?? null) {
            throw new Exception('Unrecognized grouping [' . $grouping . ']');
        } else {
            $groupings[] = $grouping;
        }
    }

    $line->_grouping = $grouping;
}

if (!($groupingInfo->groupings ?? null)) {
    sort($groupings);
}

// sort by grouping

if ($lines) {
    usort($lines, function ($a, $b) use ($groupings): int {
        return array_search($a->_grouping, $groupings) <=> array_search($b->_grouping, $groupings);
    });
}

// compute summaries

if ($groupingInfo) {
    foreach ($lines ?? [] as $line) {
        if (!$summary = $summaries[$line->_grouping] ?? null) {
            $summary = $summaries[$line->_grouping] = (object) [];

            foreach ($fields as $field) {
                foreach ($field->summary as $fs) {
                    $summary->{$fs->alias} = match ($fs->scheme) {
                        'sum' => $_opening->{$field->name},
                        'average' => [],
                        'max' => null,
                        'min' => null,
                        default => '0.00',
                    };
                }
            }
        }

        foreach ($fields as $field) {
            foreach ($field->summary as $fs) {
                $alias = $fs->alias;

                if (isset($line->{$field->name})) {
                    switch ($fs->scheme) {
                        case 'sum':
                            $_opening->$alias = bcadd($_opening->$alias, $line->{$field->name}, 2);
                            // no break
                        case 'groupsum':
                            $summary->$alias = bcadd($summary->$alias, $line->{$field->name}, 2);
                            break;
                        case 'average':
                            $summary->$alias[] = $line->{$field->name};
                            break;
                        case 'first':
                            $summary->$alias ??= $line->{$field->name};
                            break;
                        case 'last':
                            $summary->$alias = $line->{$field->name};
                            break;
                        case 'max':
                            $summary->$alias = max($summary->$alias ?? -INF, $line->{$field->name});
                            break;
                        case 'min':
                            $summary->$alias = min($summary->$alias ?? INF, $line->{$field->name});
                    }
                }
            }
        }
    }
}

// summary scheme 'average' - time to resolve

foreach ($fields as $field) {
    foreach ($field->summary as $fs) {
        if ($fs->scheme === 'average' && @$summary->$alias) {
            $alias = $fs->alias;

            foreach ($summaries as $summary) {
                if (isset($summary->$alias) && $denom = count($summary->$alias)) {
                    $summary->$alias = bcdiv(array_sum($summary->$alias), $denom, $field->dp ?? 0);
                } else {
                    $summary->$alias = null;
                }
            }
        }
    }
}

$generic = (object) array_map(fn ($values) => count($values) == 1 ? reset($values) : null, $generic_builder);

$showasOptions = $ledger->showas();
$showas = reset($showasOptions);
$showasOverride = $ledger->showasOverride();

if (count($showasOptions) > 1) {
    $showasCvs = new Showas('showas', [
        'disabled' => (bool) $showasOverride,
    ]);

    $showasCvs->options = $showasOptions;

    if (!$showasCvs->value) {
        $showasCvs->value = $showas;
    }

    $showas = $showasCvs->value;

    ContextVariableSet::put('showas', $showasCvs);
}

$showas = $showasOverride ?? $showas;

$error = $lines === null ? $ledger->error() : null;

if ($verified_data = $ledger->verifiedData()) {
    foreach (array_diff(array_keys($verified_data), ['initial']) as $grouping) {
        $lastgroup = null;
        $found = false;

        foreach ($lines as $_line) {
            if ($_line->_grouping === $grouping) {
                $found = true;

                break;
            }

            if ($_line->_grouping > $grouping) {
                break;
            }

            $lastgroup = $_line->_grouping;
        }

        if (!$found) {
            $line = (object) [
                '_skip' => true,
                '_grouping' => $grouping,
            ];

            $summary = (object) [];

            foreach ($fields as $field) {
                foreach ($field->summary as $fs) {
                    $alias = $fs->alias;

                    switch ($fs->scheme) {
                        case 'sum':
                        case 'groupsum':
                            $summary->$alias = $lastgroup ? $summaries[$lastgroup]->$alias : $opening;
                            $line->{$field->name} = '0.00';
                            break;
                        case 'average':
                        case 'first':
                        case 'last':
                        case 'max':
                        case 'min':
                            $line->{$field->name} = '0.00';
                            $summary->$alias = $summaries[$lastgroup]->$alias;
                    }
                }
            }

            $lines[] = $line;
            $summaries[$grouping] = $summary;

            if (!($groupingInfo->groupings ?? null)) {
                $groupings[] = $grouping;
            }
        }
    }
}

// sort lines by grouping again

if (!($groupingInfo->groupings ?? null)) {
    sort($groupings);
}

if ($lines) {
    usort($lines, function ($a, $b) use ($groupings): int {
        return array_search($a->_grouping, $groupings) <=> array_search($b->_grouping, $groupings);
    });
}

uksort($summaries, function ($a, $b) use ($groupings): int {
    return ($a !== 'initial') <=> ($b !== 'initial')
        ?: array_search($a, $groupings) <=> array_search($b, $groupings);
});

$title = $ledger->title();
$lineMetas = [];

foreach ($lines as $i => $line) {
    $lineMetas[$i]['grouping'] = $line->_grouping;
    unset($line->_grouping);
}

return compact(
    'baseUrl',
    'error',
    'fields',
    'generic',
    'graphfields',
    'groupings',
    'ledger',
    'lines',
    'lineMetas',
    'showas',
    'summaries',
    'title',
    'verified_data',
);
