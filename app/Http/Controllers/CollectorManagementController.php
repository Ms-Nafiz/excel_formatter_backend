<?php

namespace App\Http\Controllers;

use App\Models\Collector;
use App\Models\EasyEBillingCollection;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CollectorManagementController extends Controller
{
    /**
     * List all Collectors with assigned areas and tracked EasyEBilling collection totals
     */
    public function index(Request $request)
    {
        $query = Collector::with('areas');

        $search = trim((string)$request->input('search'));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%' . $search . '%')
                    ->orWhere('email', 'like', '%' . $search . '%')
                    ->orWhere('phone', 'like', '%' . $search . '%');
            });
        }

        $collectors = $query->orderBy('name', 'asc')->get();

        // Aggregate live tracked collection totals (email match first, then address/area fallback)
        $todayYmd = Carbon::now()->format('Y-m-d');
        $monthStart = Carbon::now()->startOfMonth()->format('Y-m-d');
        $monthEnd = Carbon::now()->endOfMonth()->format('Y-m-d');

        $attributionCtx = EasyEBillingCollection::buildAttributionContext();
        $monthRows = EasyEBillingCollection::whereBetween('collection_date', [$monthStart, $monthEnd])
            ->select('id', 'collected_by', 'area_name', 'address', 'amount', 'collection_date')
            ->get();

        $todayStats = [];
        $monthStats = [];
        foreach ($monthRows as $ebRow) {
            $resolved = EasyEBillingCollection::resolveCollectorForRow($ebRow, $attributionCtx);
            $cKey = strtolower(trim((string)$resolved['collector_name']));
            if ($cKey === '') {
                continue;
            }
            $amt = (float)$ebRow->amount;

            if (!isset($monthStats[$cKey])) {
                $monthStats[$cKey] = ['amount' => 0.0, 'count' => 0];
            }
            $monthStats[$cKey]['amount'] += $amt;
            $monthStats[$cKey]['count']++;

            $rowDate = $ebRow->collection_date ? $ebRow->collection_date->format('Y-m-d') : '';
            if ($rowDate === $todayYmd) {
                if (!isset($todayStats[$cKey])) {
                    $todayStats[$cKey] = ['amount' => 0.0, 'count' => 0];
                }
                $todayStats[$cKey]['amount'] += $amt;
                $todayStats[$cKey]['count']++;
            }
        }

        $collectors->transform(function ($collector) use ($todayStats, $monthStats) {
            $cKey = strtolower(trim((string)$collector->name));
            $tStat = $todayStats[$cKey] ?? null;
            $mStat = $monthStats[$cKey] ?? null;

            $collector->today_collection = $tStat ? round((float)$tStat['amount'], 2) : 0.0;
            $collector->today_receipts = $tStat ? (int)$tStat['count'] : 0;
            $collector->month_collection = $mStat ? round((float)$mStat['amount'], 2) : 0.0;
            $collector->month_receipts = $mStat ? (int)$mStat['count'] : 0;
            return $collector;
        });

        return response()->json([
            'collectors' => $collectors,
            'total' => $collectors->count(),
            'today_date' => $todayYmd,
            'month_label' => Carbon::now()->format('F Y'),
        ], 200);
    }

    /**
     * Store new Collector and assign multiple areas
     */
    public function store(Request $request)
    {
        $rawEmail = trim((string)$request->input('email'));
        if ($rawEmail === '') {
            $request->merge(['email' => null]);
        } else {
            $request->merge(['email' => strtolower($rawEmail)]);
        }

        $fields = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['nullable', 'email', 'max:255', Rule::unique('collectors', 'email')],
            'phone' => 'nullable|string|max:50',
            'area_ids' => 'nullable|array',
            'area_ids.*' => 'exists:areas,id',
        ]);

        $collector = Collector::create([
            'name' => trim($fields['name']),
            'email' => !empty($fields['email']) ? strtolower(trim($fields['email'])) : null,
            'phone' => isset($fields['phone']) ? trim($fields['phone']) : null,
            'status' => 'active',
        ]);

        if (isset($fields['area_ids'])) {
            $collector->areas()->sync($fields['area_ids']);
        }

        $collector->load('areas');

        return response()->json([
            'message' => 'Collector created & areas assigned successfully!',
            'collector' => $collector,
        ], 201);
    }

    /**
     * Update Collector & sync multiple areas
     */
    public function update(Request $request, $id)
    {
        $collector = Collector::findOrFail($id);

        $rawEmail = trim((string)$request->input('email'));
        if ($rawEmail === '') {
            $request->merge(['email' => null]);
        } else {
            $request->merge(['email' => strtolower($rawEmail)]);
        }

        $fields = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['nullable', 'email', 'max:255', Rule::unique('collectors', 'email')->ignore($collector->id)],
            'phone' => 'nullable|string|max:50',
            'area_ids' => 'nullable|array',
            'area_ids.*' => 'exists:areas,id',
        ]);

        $collector->update([
            'name' => trim($fields['name']),
            'email' => !empty($fields['email']) ? strtolower(trim($fields['email'])) : null,
            'phone' => isset($fields['phone']) ? trim($fields['phone']) : null,
        ]);

        if (isset($fields['area_ids'])) {
            $collector->areas()->sync($fields['area_ids']);
        }

        $collector->load('areas');

        return response()->json([
            'message' => 'Collector details updated successfully!',
            'collector' => $collector,
        ], 200);
    }

    /**
     * Delete Collector
     */
    public function destroy($id)
    {
        $collector = Collector::findOrFail($id);
        $collector->areas()->detach();
        $collector->delete();

        return response()->json([
            'message' => 'Collector deleted successfully!',
        ], 200);
    }
}
