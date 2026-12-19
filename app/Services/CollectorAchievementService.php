<?php

namespace App\Services;

use App\Models\Collector;
use App\Models\CustomerCollection;
use App\Models\CustomerMonthlyBilling;
use App\Models\EasyEBillingCollection;
use App\Models\ProcessedFile;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CollectorAchievementService
{
    /**
     * Normalize Bangladeshi phone numbers for reliable cross-system matching.
     * Example: "+880 1712-345678", "8801712345678", "1712345678" => "01712345678"
     */
    public static function normalizePhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if ($digits === null || $digits === '') {
            return '';
        }

        if (strlen($digits) === 13 && str_starts_with($digits, '880')) {
            return '0' . substr($digits, 3);
        }

        if (strlen($digits) === 10 && str_starts_with($digits, '1')) {
            return '0' . $digits;
        }

        return $digits;
    }

    /**
     * Build full Target vs Collection Achievement report for a billing month.
     * Pass $user = null for server-to-server integration calls (uses latest completed file globally).
     */
    public function buildReport(?string $billingMonth = null, ?User $user = null): array
    {
        $billingMonth = trim((string) $billingMonth);

        // Fetch available months from ProcessedFiles, Collections, and CustomerRecords
        $pfMonths = ProcessedFile::where('status', 'completed')
            ->whereNotNull('billing_month')
            ->where('billing_month', '!=', '')
            ->when($user && !$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->distinct()
            ->pluck('billing_month')
            ->toArray();

        $colMonths = CustomerCollection::whereNotNull('billing_month')
            ->where('billing_month', '!=', '')
            ->distinct()
            ->pluck('billing_month')
            ->toArray();

        $recMonths = CustomerMonthlyBilling::whereNotNull('billing_month')
            ->where('billing_month', '!=', '')
            ->distinct()
            ->pluck('billing_month')
            ->toArray();

        $ebMonths = EasyEBillingCollection::whereNotNull('collection_date')
            ->selectRaw("DATE_FORMAT(collection_date, '%M %Y') as m")
            ->distinct()
            ->pluck('m')
            ->toArray();

        $availableMonths = array_values(array_unique(array_filter(array_merge($colMonths, $pfMonths, $recMonths, $ebMonths))));

        // Sort months descending by parsed date
        usort($availableMonths, function ($a, $b) {
            try {
                $ta = Carbon::parse("01 " . $a)->timestamp;
                $tb = Carbon::parse("01 " . $b)->timestamp;
                return $tb <=> $ta;
            } catch (\Throwable $e) {
                return strcasecmp($b, $a);
            }
        });

        // If no month selected, pick latest month
        if ($billingMonth === '') {
            $billingMonth = !empty($availableMonths) ? $availableMonths[0] : Carbon::now()->format('F Y');
        }

        // 1. Resolve active ProcessedFile for the requested billing month to avoid historical multi-upload duplication
        $fileQuery = ProcessedFile::where('status', 'completed')
            ->where(function ($q) use ($billingMonth) {
                $q->where('billing_month', $billingMonth)
                    ->orWhere('billing_month', 'LIKE', '%' . $billingMonth . '%');
            });

        if ($user && !$user->isAdmin()) {
            $fileQuery->where('user_id', $user->id);
        }

        $latestFile = $fileQuery->latest('id')->first();

        if (!$latestFile) {
            $latestFile = ProcessedFile::where('status', 'completed')
                ->where(function ($q) use ($billingMonth) {
                    $q->where('billing_month', $billingMonth)
                        ->orWhere('billing_month', 'LIKE', '%' . $billingMonth . '%');
                })
                ->latest('id')
                ->first();
        }

        $targetQuery = CustomerMonthlyBilling::query();
        if ($latestFile) {
            $targetQuery->where('processed_file_id', $latestFile->id);
        } else {
            // Fallback to highest processed_file_id containing records for this billing month
            $latestFileId = CustomerMonthlyBilling::where('billing_month', $billingMonth)->max('processed_file_id');
            if ($latestFileId) {
                $targetQuery->where('processed_file_id', $latestFileId);
            } else {
                $targetQuery->where('billing_month', $billingMonth);
            }
        }

        $targetRecords = $targetQuery
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'Inactive');
            })
            ->select(
                'collector_name',
                DB::raw('COUNT(id) as total_customers'),
                DB::raw('SUM(monthly_rent) as sum_rent'),
                DB::raw('SUM(previous_dues) as sum_dues'),
                DB::raw('SUM(actual_bill) as sum_actual_bill'),
                DB::raw('SUM(fifty_percent) as sum_fifty_percent'),
                DB::raw('SUM(target) as sum_target')
            )
            ->groupBy('collector_name')
            ->get()
            ->keyBy(function ($item) {
                $name = trim((string) $item->collector_name);
                return empty($name) ? 'Unassigned / Unmapped' : $name;
            });

        // 2. Fetch Collection Metrics per Collector (EasyEBilling + legacy CustomerCollection)
        $attributionCtx = EasyEBillingCollection::buildAttributionContext();
        $collectorNameToEmail = $attributionCtx['name_to_email'];
        $canonicalNamesByLower = $attributionCtx['canonical_names'];
        foreach ($targetRecords->keys() as $tName) {
            $canonicalNamesByLower[strtolower($tName)] = $tName;
        }

        $collectionStats = [];
        $addCollectionStat = function (
            string $rawCollectorName,
            float $amount,
            int $receipts,
            float $cashAmt = 0.0,
            float $otherAmt = 0.0,
            ?string $email = null,
            bool $unmappedEmail = false,
            float $areaRoutedAmt = 0.0,
            int $areaRoutedCount = 0
        ) use (&$collectionStats, $canonicalNamesByLower) {
            $keyLower = strtolower(trim($rawCollectorName));
            $displayName = $canonicalNamesByLower[$keyLower] ?? trim($rawCollectorName);
            if ($displayName === '') {
                $displayName = 'Unassigned / Unmapped';
            }

            if (!isset($collectionStats[$displayName])) {
                $collectionStats[$displayName] = [
                    'total_receipts' => 0,
                    'sum_collected' => 0.0,
                    'cash_collected' => 0.0,
                    'other_collected' => 0.0,
                    'area_routed_amount' => 0.0,
                    'area_routed_count' => 0,
                    'collector_email' => $email,
                    'is_unmapped_email' => $unmappedEmail,
                ];
            }

            $collectionStats[$displayName]['total_receipts'] += $receipts;
            $collectionStats[$displayName]['sum_collected'] += $amount;
            $collectionStats[$displayName]['cash_collected'] += $cashAmt;
            $collectionStats[$displayName]['other_collected'] += $otherAmt;
            $collectionStats[$displayName]['area_routed_amount'] += $areaRoutedAmt;
            $collectionStats[$displayName]['area_routed_count'] += $areaRoutedCount;
            if ($email && empty($collectionStats[$displayName]['collector_email'])) {
                $collectionStats[$displayName]['collector_email'] = $email;
            }
            if (!$unmappedEmail) {
                $collectionStats[$displayName]['is_unmapped_email'] = false;
            }
        };

        // 2A. EasyEBilling synced collections within the selected month
        try {
            $parsedMonth = Carbon::parse("01 " . $billingMonth);
            $monthStart = $parsedMonth->copy()->startOfMonth()->format('Y-m-d');
            $monthEnd = $parsedMonth->copy()->endOfMonth()->format('Y-m-d');

            $ebRows = EasyEBillingCollection::whereBetween('collection_date', [$monthStart, $monthEnd])
                ->select('id', 'collected_by', 'area_name', 'address', 'amount', 'method')
                ->get();

            foreach ($ebRows as $ebRow) {
                $resolved = EasyEBillingCollection::resolveCollectorForRow($ebRow, $attributionCtx);
                $amt = (float) $ebRow->amount;
                $isCash = strcasecmp((string) ($ebRow->method ?: 'CASH'), 'CASH') === 0;
                $isAreaRouted = ($resolved['match_type'] === 'area');

                $addCollectionStat(
                    $resolved['collector_name'],
                    $amt,
                    1,
                    $isCash ? $amt : 0.0,
                    $isCash ? 0.0 : $amt,
                    $resolved['collector_email'],
                    $resolved['is_unmapped'],
                    $isAreaRouted ? $amt : 0.0,
                    $isAreaRouted ? 1 : 0
                );
            }
        } catch (\Throwable $e) {
            // Non-parseable custom billing_month strings fall back to CustomerCollection matching only
        }

        // 2B. Legacy Excel uploaded CustomerCollection records for this billing month
        $legacyRows = CustomerCollection::where('billing_month', $billingMonth)
            ->select(
                'collector_name',
                DB::raw('COUNT(id) as total_receipts'),
                DB::raw('SUM(amount_paid) as sum_collected'),
                DB::raw("SUM(CASE WHEN UPPER(COALESCE(payment_method, 'Cash')) = 'CASH' THEN amount_paid ELSE 0 END) as cash_collected"),
                DB::raw("SUM(CASE WHEN UPPER(COALESCE(payment_method, 'Cash')) != 'CASH' THEN amount_paid ELSE 0 END) as other_collected")
            )
            ->groupBy('collector_name')
            ->get();

        foreach ($legacyRows as $legRow) {
            $rawName = trim((string) $legRow->collector_name);
            $name = empty($rawName) ? 'Unassigned / Unmapped' : $rawName;
            $mappedEmail = $collectorNameToEmail[strtolower($name)] ?? null;
            $addCollectionStat(
                $name,
                (float) $legRow->sum_collected,
                (int) $legRow->total_receipts,
                (float) $legRow->cash_collected,
                (float) $legRow->other_collected,
                $mappedEmail,
                false
            );
        }

        // 3. Merge all unique collectors
        $allCollectors = array_unique(array_merge(
            $targetRecords->keys()->toArray(),
            array_keys($collectionStats)
        ));

        usort($allCollectors, function ($a, $b) {
            if (Str::contains(strtolower($a), 'unassigned')) return 1;
            if (Str::contains(strtolower($b), 'unassigned')) return -1;
            return strcasecmp($a, $b);
        });

        $collectorBreakdown = [];
        $grandTarget = 0.0;
        $grandCollected = 0.0;
        $grandCustomers = 0;
        $grandReceipts = 0;

        foreach ($allCollectors as $name) {
            $tObj = $targetRecords->get($name);
            $cObj = $collectionStats[$name] ?? null;

            $target = $tObj ? (float) $tObj->sum_target : 0.0;
            $actualBill = $tObj ? (float) $tObj->sum_actual_bill : 0.0;
            $duesHalf = $tObj ? (float) $tObj->sum_fifty_percent : 0.0;
            $collected = $cObj ? (float) $cObj['sum_collected'] : 0.0;
            $cashCollected = $cObj ? (float) $cObj['cash_collected'] : 0.0;
            $otherCollected = $cObj ? (float) $cObj['other_collected'] : 0.0;
            $areaRoutedAmount = $cObj ? (float) $cObj['area_routed_amount'] : 0.0;
            $areaRoutedCount = $cObj ? (int) $cObj['area_routed_count'] : 0;
            $custCount = $tObj ? (int) $tObj->total_customers : 0;
            $recCount = $cObj ? (int) $cObj['total_receipts'] : 0;
            $mappedEmail = $cObj['collector_email'] ?? ($collectorNameToEmail[strtolower($name)] ?? null);
            $isUnmappedEmail = $cObj ? (bool) $cObj['is_unmapped_email'] : false;

            $achievedPct = ($target > 0)
                ? round(($collected / $target) * 100, 2)
                : ($collected > 0 ? 100.0 : 0.0);

            $remaining = max(0.0, $target - $collected);
            $surplus = max(0.0, $collected - $target);

            $status = 'Needs Attention';
            $statusLabel = 'মনোযোগ প্রয়োজন (<৪০%)';
            if ($achievedPct >= 100.0) {
                $status = 'Achieved';
                $statusLabel = 'অর্জিত (≥১০০%)';
            } elseif ($achievedPct >= 70.0) {
                $status = 'On Track';
                $statusLabel = 'সন্তোষজনক (৭০-৯৯%)';
            } elseif ($achievedPct >= 40.0) {
                $status = 'In Progress';
                $statusLabel = 'চলমান (৪০-৬৯%)';
            }

            $collectorBreakdown[] = [
                'collector_name' => $name,
                'collector_email' => $mappedEmail,
                'is_unmapped_email' => $isUnmappedEmail,
                'target_amount' => $target,
                'assigned_target' => $target,
                'target_actual_bill' => $actualBill,
                'target_dues_component' => $duesHalf,
                'collected_amount' => round($collected, 2),
                'total_collected' => round($collected, 2),
                'cash_collected' => round($cashCollected, 2),
                'other_collected' => round($otherCollected, 2),
                'area_routed_amount' => round($areaRoutedAmount, 2),
                'area_routed_count' => $areaRoutedCount,
                'achievement_percentage' => $achievedPct,
                'achievement_rate' => $achievedPct,
                'remaining_amount' => round($remaining, 2),
                'surplus_amount' => round($surplus, 2),
                'customer_count' => $custCount,
                'receipt_count' => $recCount,
                'status' => $status,
                'status_label' => $statusLabel,
                'has_target_data' => ($tObj !== null),
                'has_collection_data' => ($cObj !== null),
            ];

            $grandTarget += $target;
            $grandCollected += $collected;
            $grandCustomers += $custCount;
            $grandReceipts += $recCount;
        }

        $grandPercentage = ($grandTarget > 0)
            ? round(($grandCollected / $grandTarget) * 100, 2)
            : ($grandCollected > 0 ? 100.0 : 0.0);

        $grandRemaining = max(0.0, $grandTarget - $grandCollected);
        $grandSurplus = max(0.0, $grandCollected - $grandTarget);

        $topPerformer = null;
        if (!empty($collectorBreakdown)) {
            $sortedByCol = $collectorBreakdown;
            usort($sortedByCol, fn($a, $b) => $b['collected_amount'] <=> $a['collected_amount']);
            if (!empty($sortedByCol) && $sortedByCol[0]['collected_amount'] > 0) {
                $topPerformer = [
                    'name' => $sortedByCol[0]['collector_name'],
                    'collector_name' => $sortedByCol[0]['collector_name'],
                    'achievement_rate' => $sortedByCol[0]['achievement_rate'],
                    'achievement_percentage' => $sortedByCol[0]['achievement_percentage'],
                    'collected' => $sortedByCol[0]['collected_amount'],
                    'collected_amount' => $sortedByCol[0]['collected_amount'],
                    'target' => $sortedByCol[0]['target_amount'],
                    'target_amount' => $sortedByCol[0]['target_amount'],
                ];
            }
        }

        return [
            'success' => true,
            'billing_month' => $billingMonth,
            'selected_month' => $billingMonth,
            'available_months' => $availableMonths,
            'summary' => [
                'total_target' => round($grandTarget, 2),
                'total_collected' => round($grandCollected, 2),
                'achievement_percentage' => $grandPercentage,
                'overall_achievement_rate' => $grandPercentage,
                'remaining_amount' => round($grandRemaining, 2),
                'total_remaining' => round($grandRemaining, 2),
                'surplus_amount' => round($grandSurplus, 2),
                'total_customers' => $grandCustomers,
                'total_receipts' => $grandReceipts,
                'total_collections_count' => $grandReceipts,
                'total_collectors' => count($collectorBreakdown),
                'top_performer' => $topPerformer,
            ],
            'collectors' => $collectorBreakdown,
            'data' => $collectorBreakdown,
        ];
    }

    /**
     * Find a single collector's monthly target & collection achievement by normalized phone number.
     */
    public function getCollectorAchievementByPhone(string $phone, ?string $billingMonth = null): array
    {
        $normalizedInput = self::normalizePhone($phone);
        $report = $this->buildReport($billingMonth, null);

        if ($normalizedInput === '') {
            return [
                'success' => false,
                'mapped' => false,
                'message' => 'A valid phone number is required.',
                'billing_month' => $report['billing_month'],
                'available_months' => $report['available_months'],
            ];
        }

        // Prefer active collectors first, then fallback to any collector matching normalized phone
        $collectors = Collector::orderByRaw("CASE WHEN LOWER(COALESCE(status, 'active')) = 'active' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'phone', 'status']);

        $matchedCollector = $collectors->first(function (Collector $c) use ($normalizedInput) {
            return self::normalizePhone($c->phone) === $normalizedInput;
        });

        if (!$matchedCollector) {
            return [
                'success' => false,
                'mapped' => false,
                'message' => 'No collector found matching this phone number.',
                'phone' => $normalizedInput,
                'billing_month' => $report['billing_month'],
                'available_months' => $report['available_months'],
            ];
        }

        $targetNameLower = strtolower(trim((string) $matchedCollector->name));
        $targetEmailLower = strtolower(trim((string) $matchedCollector->email));

        $matchedRow = null;
        foreach ($report['collectors'] as $row) {
            $rowNameLower = strtolower(trim((string) ($row['collector_name'] ?? '')));
            $rowEmailLower = strtolower(trim((string) ($row['collector_email'] ?? '')));

            if ($rowNameLower !== '' && $rowNameLower === $targetNameLower) {
                $matchedRow = $row;
                break;
            }

            if ($targetEmailLower !== '' && $rowEmailLower !== '' && $rowEmailLower === $targetEmailLower) {
                $matchedRow = $row;
                break;
            }
        }

        if ($matchedRow === null) {
            $matchedRow = [
                'collector_name' => $matchedCollector->name,
                'collector_email' => $matchedCollector->email,
                'is_unmapped_email' => false,
                'target_amount' => 0.0,
                'assigned_target' => 0.0,
                'target_actual_bill' => 0.0,
                'target_dues_component' => 0.0,
                'collected_amount' => 0.0,
                'total_collected' => 0.0,
                'cash_collected' => 0.0,
                'other_collected' => 0.0,
                'area_routed_amount' => 0.0,
                'area_routed_count' => 0,
                'achievement_percentage' => 0.0,
                'achievement_rate' => 0.0,
                'remaining_amount' => 0.0,
                'surplus_amount' => 0.0,
                'customer_count' => 0,
                'receipt_count' => 0,
                'status' => 'No Data',
                'status_label' => 'এই মাসের ডেটা নেই',
                'has_target_data' => false,
                'has_collection_data' => false,
            ];
        }

        return [
            'success' => true,
            'mapped' => true,
            'billing_month' => $report['billing_month'],
            'available_months' => $report['available_months'],
            'collector' => [
                'id' => $matchedCollector->id,
                'name' => $matchedCollector->name,
                'phone' => $matchedCollector->phone,
                'email' => $matchedCollector->email,
                'status' => $matchedCollector->status,
            ],
            'achievement' => $matchedRow,
        ];
    }
}
