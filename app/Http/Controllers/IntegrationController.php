<?php

namespace App\Http\Controllers;

use App\Services\CollectorAchievementService;
use Illuminate\Http\Request;

class IntegrationController extends Controller
{
    /**
     * Read-only endpoint for MobileApp backend to fetch a single collector's
     * monthly target & collection achievement matched by phone number.
     */
    public function collectorAchievement(Request $request, CollectorAchievementService $service)
    {
        $request->validate([
            'phone' => 'required|string|max:30',
            'billing_month' => 'nullable|string|max:50',
        ]);

        $result = $service->getCollectorAchievementByPhone(
            (string) $request->query('phone'),
            $request->query('billing_month')
        );

        $status = !empty($result['mapped']) ? 200 : 404;

        return response()->json($result, $status);
    }
}
