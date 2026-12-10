<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EasyEBillingCollection extends Model
{
    use HasFactory;

    protected $table = 'easyebilling_collections';

    protected $fillable = [
        'easyebilling_id',
        'customer_id',
        'customer_name',
        'address',
        'area_name',
        'collected_date_label',
        'collected_at',
        'collection_date',
        'amount',
        'collected_by',
        'method',
        'cas',
        'box',
        'inv_no',
        'unique_code',
    ];

    protected $casts = [
        'collected_at' => 'datetime',
        'collection_date' => 'date:Y-m-d',
        'amount' => 'float',
    ];

    /**
     * Build lookup tables for attributing collections:
     * 1) Email match against collectors.email
     * 2) Fallback Area extraction from address/area_name -> assigned active collector
     */
    public static function buildAttributionContext(): array
    {
        $collectors = Collector::select('id', 'name', 'email', 'status')
            ->orderBy('id')
            ->get();

        $emailToCollectorName = [];
        $nameToCollectorEmail = [];
        $canonicalNamesByLower = [];

        foreach ($collectors as $c) {
            $name = trim((string)$c->name);
            if ($name === '') {
                continue;
            }
            $canonicalNamesByLower[strtolower($name)] = $name;

            $email = strtolower(trim((string)$c->email));
            if ($email !== '') {
                $emailToCollectorName[$email] = $name;
                if (!isset($nameToCollectorEmail[strtolower($name)])) {
                    $nameToCollectorEmail[strtolower($name)] = $email;
                }
            }
        }

        $areas = Area::with(['collectors' => function ($q) {
            $q->where('status', 'active')->orderBy('id');
        }])->get();

        $areaList = [];
        $areaByLower = [];
        $areaByNorm = [];

        foreach ($areas as $area) {
            $areaName = trim((string)$area->name);
            if ($areaName === '') {
                continue;
            }

            $assigned = $area->collectors->first();
            $assignedName = $assigned ? trim((string)$assigned->name) : null;
            if ($assignedName === '') {
                $assignedName = null;
            }

            $norm = preg_replace('/[^a-z0-9]/i', '', strtolower($areaName));
            $entry = [
                'area_name' => $areaName,
                'lower' => strtolower($areaName),
                'norm' => $norm,
                'collector_name' => $assignedName,
            ];

            $areaList[] = $entry;
            $areaByLower[$entry['lower']] = $entry;
            if ($norm !== '') {
                $areaByNorm[$norm] = $entry;
            }
        }

        // Longest area names first so "Banani-2" matches before "Banani" and "Staff Road-2" before "Staff Road"
        usort($areaList, fn($a, $b) => strlen($b['area_name']) <=> strlen($a['area_name']));

        return [
            'email_to_collector' => $emailToCollectorName,
            'name_to_email' => $nameToCollectorEmail,
            'canonical_names' => $canonicalNamesByLower,
            'areas_sorted' => $areaList,
            'area_by_lower' => $areaByLower,
            'area_by_norm' => $areaByNorm,
        ];
    }

    /**
     * Detect the matching Area entry from a collection row's address or area_name.
     */
    public static function detectAreaEntry(self $row, array $context): ?array
    {
        $rawArea = trim((string)$row->area_name);
        $rawAddress = trim((string)$row->address);

        // 1. Check comma-separated parts of address first (exact match)
        if ($rawAddress !== '') {
            $parts = array_map('trim', explode(',', $rawAddress));
            foreach ($parts as $part) {
                if ($part === '') {
                    continue;
                }
                $partLower = strtolower($part);
                if (isset($context['area_by_lower'][$partLower])) {
                    return $context['area_by_lower'][$partLower];
                }
            }
        }

        // 2. Check stored area_name
        if ($rawArea !== '') {
            $areaLower = strtolower($rawArea);
            $areaNorm = preg_replace('/[^a-z0-9]/i', '', $areaLower);
            if (isset($context['area_by_lower'][$areaLower])) {
                return $context['area_by_lower'][$areaLower];
            }
            if ($areaNorm !== '' && isset($context['area_by_norm'][$areaNorm])) {
                return $context['area_by_norm'][$areaNorm];
            }
        }

        // 3. Word-boundary / substring scan on full address (longest area names first)
        if ($rawAddress !== '') {
            $normAddress = preg_replace('/[^a-z0-9]/i', '', strtolower($rawAddress));
            foreach ($context['areas_sorted'] as $entry) {
                if (preg_match('/(?<![a-z0-9])' . preg_quote($entry['area_name'], '/') . '(?![a-z0-9])/i', $rawAddress)) {
                    return $entry;
                }
                if (strlen($entry['norm']) >= 5 && str_contains($normAddress, $entry['norm'])) {
                    return $entry;
                }
            }
        }

        return null;
    }

    /**
     * Resolve which collector a collection row belongs to:
     * 0) Priority area override: CMH & ISPR always map to CMH & ISPR collector names
     * 1) Match collected_by email against collectors.email
     * 2) If not matched, map detected area from address/area_name to that area's assigned collector
     */
    public static function resolveCollectorForRow(self $row, array $context): array
    {
        $emailKey = strtolower(trim((string)$row->collected_by));
        $detectedArea = self::detectAreaEntry($row, $context);

        // 0. Priority override for CMH and ISPR areas
        if ($detectedArea && in_array($detectedArea['lower'], ['cmh', 'ispr'], true)) {
            $overrideName = $detectedArea['collector_name'] ?: strtoupper($detectedArea['area_name']);
            return [
                'collector_name' => $overrideName,
                'collector_email' => $context['name_to_email'][strtolower($overrideName)] ?? null,
                'original_email' => $emailKey !== '' ? $emailKey : null,
                'match_type' => 'area',
                'matched_area' => $detectedArea['area_name'],
                'is_unmapped' => false,
            ];
        }

        // 1. Primary: Email match
        if ($emailKey !== '' && isset($context['email_to_collector'][$emailKey])) {
            $collectorName = $context['email_to_collector'][$emailKey];
            return [
                'collector_name' => $collectorName,
                'collector_email' => $emailKey,
                'original_email' => $emailKey,
                'match_type' => 'email',
                'matched_area' => $row->area_name ?: ($detectedArea['area_name'] ?? null),
                'is_unmapped' => false,
            ];
        }

        // 2. Fallback: Use detected Area's assigned Collector
        if ($detectedArea && !empty($detectedArea['collector_name'])) {
            $collectorName = $detectedArea['collector_name'];
            return [
                'collector_name' => $collectorName,
                'collector_email' => $context['name_to_email'][strtolower($collectorName)] ?? null,
                'original_email' => $emailKey !== '' ? $emailKey : null,
                'match_type' => 'area',
                'matched_area' => $detectedArea['area_name'],
                'is_unmapped' => false,
            ];
        }

        // 3. Unmapped fallback
        $rawArea = trim((string)$row->area_name);
        return [
            'collector_name' => $emailKey !== '' ? $emailKey : 'Unassigned / Unmapped',
            'collector_email' => $emailKey !== '' ? $emailKey : null,
            'original_email' => $emailKey !== '' ? $emailKey : null,
            'match_type' => 'unmapped',
            'matched_area' => $rawArea !== '' ? $rawArea : null,
            'is_unmapped' => ($emailKey !== ''),
        ];
    }
}
