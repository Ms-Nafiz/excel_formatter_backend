<?php

namespace App\Http\Controllers;

use App\Exceptions\EasyEBillingVerificationRequiredException;
use App\Models\Area;
use App\Models\Collector;
use App\Models\Customer;
use App\Models\CustomerCollection;
use App\Models\CustomerMonthlyBilling;
use App\Models\EasyEBillingCollection;
use App\Models\EasyEBillingCollectorReceive;
use App\Models\ProcessedFile;
use App\Services\EasyEBillingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerCollectionController extends Controller
{
    /**
     * Download a clean, professionally formatted Sample / Demo Excel Template
     */
    public function downloadSampleTemplate()
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Noto Sans Bengali');
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Collection Template');

        // Header Title Banner
        $sheet->setCellValue('A1', 'CHITTAGONG COMMUNICATIONS LTD - CUSTOMER COLLECTION TEMPLATE');
        $sheet->mergeCells('A1:I1');
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF'], 'name' => 'Noto Sans Bengali'],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(32);

        // Subtitle Instructions
        $sheet->setCellValue('A2', 'INSTRUCTIONS: "Customer ID", "Payment Date" and "Amount Paid" are mandatory. If "Collector Name" is blank, providing "Address" will automatically detect Area & assign the Collector!');
        $sheet->mergeCells('A2:I2');
        $sheet->getStyle('A2')->applyFromArray([
            'font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => 'E2E8F0'], 'name' => 'Noto Sans Bengali'],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '334155']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(22);

        // Row 3 is an empty spacing row
        $sheet->getRowDimension(3)->setRowHeight(8);

        // Column Headers (Row 4)
        $headers = [
            'Customer ID *',
            'Customer Name',
            'Address (Combined)',
            'Payment Date (YYYY-MM-DD) *',
            'Amount Paid (৳) *',
            'Payment Method',
            'Collector Name',
            'Money Receipt No',
            'Remarks'
        ];
        $sheet->fromArray([$headers], null, 'A4');

        $sheet->getStyle('A4:I4')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF'], 'name' => 'Noto Sans Bengali'],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '059669']], // Emerald
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '047857']],
            ],
        ]);
        $sheet->getRowDimension(4)->setRowHeight(26);

        // Sample Demo Data Rows (Rows 5 to 14)
        $demoRows = [
            ['CCL-1001', 'Md. Abdul Karim', 'House # 12, Banani, Digital', '2026-09-05', 500, 'Cash', 'Mr.Shimul Mahmud', 'MR-5001', 'Monthly bill paid'],
            ['CCL-1002', 'Kamal Uddin', 'House # 45, Staff Road, Analog', '2026-09-06', 1000, 'bKash', 'Mr.Esrafil Hossen', 'TRX-82910', 'Bill + Partial Dues'],
            ['CCL-1003', 'Mrs. Nasreen Akhter', 'Flat # 4B, Banani-2, Digital', '2026-09-07', 600, 'Cash', '', 'MR-5002', 'Auto-assigned to Mr.Eyamin from Address'],
            ['CCL-1004', 'Engr. Rafiqul Islam', 'House # 88, Nirjhor, Digital', '2026-09-08', 1200, 'Nagad', '', 'TRX-94821', 'Auto-assigned to Mr.Al-Amin from Address'],
            ['CCL-1005', 'Shah Alam', 'House # 10, Seena Polly, Digital', '2026-09-10', 500, 'Cash', '', 'MR-5003', 'Auto-assigned to Mr.Golam Kibria from Address'],
            ['CCL-1006', 'Dr. Mahmudul Hasan', 'House # 23, Canbazar-E, Analog', '2026-09-11', 800, 'Bank', 'Mr.Eklas', 'CHQ-40291', 'Cheque deposit'],
            ['CCL-1007', 'Tanvir Ahmed', 'House # 15, Mostofa Kamal, Digital', '2026-09-12', 500, 'Cash', '', 'MR-5004', 'Auto-assigned to Mr.Esrafil Hossen from Address'],
            ['CCL-1008', 'Jannatul Ferdous', 'House # 7, Zia Koloni, Analog', '2026-09-14', 600, 'bKash', 'Mr.Esrafil Hossen', 'TRX-55102', 'Online bKash payment'],
            ['CCL-1009', 'Siddiqur Rahman', 'Flat # 3A, Moinul Road, Digital', '2026-09-15', 750, 'Cash', '', 'MR-5005', 'Auto-assigned to Mr.Shimul Mahmud from Address'],
            ['CCL-1010', 'Mohammad Ali', 'House # 9, Rajonigondha, Digital', '2026-09-16', 500, 'Rocket', 'Mr.Eyamin', 'TRX-30192', 'Mobile Rocket payment'],
        ];

        $sheet->fromArray($demoRows, null, 'A5');

        // Style the demo rows
        $endRow = 4 + count($demoRows);
        $sheet->getStyle("A5:I{$endRow}")->applyFromArray([
            'font' => ['size' => 11, 'name' => 'Noto Sans Bengali'],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);

        // Specific column alignments & number formats
        $sheet->getStyle("A5:A{$endRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("D5:D{$endRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("E5:E{$endRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle("E5:E{$endRow}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("F5:F{$endRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("H5:H{$endRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Zebra striping on demo rows
        for ($r = 5; $r <= $endRow; $r++) {
            $sheet->getRowDimension($r)->setRowHeight(20);
            if ($r % 2 === 0) {
                $sheet->getStyle("A{$r}:I{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFC');
            }
        }

        // Auto-fit column widths with some breathing room
        foreach (range('A', 'I') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $fileName = 'Customer_Collection_Sample_Template.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0, no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * Upload & Process Customer Collection Excel File
     */
    public function uploadExcel(Request $request)
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(300);

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:25600',
            'billing_month' => 'required|string',
            'upload_mode' => 'nullable|string|in:append,replace',
        ]);

        $file = $request->file('file');
        $billingMonth = trim($request->input('billing_month'));
        $uploadMode = $request->input('upload_mode', 'append');

        try {
            $reader = IOFactory::createReaderForFile($file->getRealPath());
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file->getRealPath());
            $sheet = $spreadsheet->getActiveSheet();

            $highestRow = $sheet->getHighestRow();
            $highestColumn = $sheet->getHighestColumn();
            $highestColumnIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestColumn);

            if ($highestRow < 2) {
                return response()->json([
                    'message' => 'The uploaded file appears to be empty or contains no data rows.'
                ], 422);
            }

            // Find Header Row: Scan first 10 rows to locate actual headers
            $headerRowIndex = 1;
            $headerMap = [];

            for ($r = 1; $r <= min(10, $highestRow); $r++) {
                $rowCols = [];
                for ($c = 1; $c <= $highestColumnIndex; $c++) {
                    $rawCell = trim((string)$sheet->getCellByColumnAndRow($c, $r)->getValue());
                    if (!empty($rawCell)) {
                        $cleanCell = strtolower(preg_replace('/[*()৳\-]/u', ' ', $rawCell));
                        $rowCols[$c] = trim($cleanCell);
                    }
                }

                // A header row must have at least 2 populated cells and not be a title/instruction banner
                if (count($rowCols) < 2) {
                    continue;
                }

                $combinedRowText = implode(' ', $rowCols);
                if (Str::contains($combinedRowText, ['instruction', 'template', 'chittagong communications'])) {
                    continue;
                }

                $hasId = false;
                $hasAmount = false;
                foreach ($rowCols as $v) {
                    if (Str::contains($v, ['customer id', 'customer_id', 'cust id', 'client id', 'id', 'emp id', 'code'])) {
                        $hasId = true;
                    }
                    if (Str::contains($v, ['amount', 'amount paid', 'paid', 'collection', 'taka', 'bill'])) {
                        $hasAmount = true;
                    }
                }

                if ($hasId && $hasAmount) {
                    $headerRowIndex = $r;
                    $headerMap = $rowCols;
                    break;
                }
            }

            // If strict (hasId && hasAmount) didn't find, accept if either found with at least 2 columns
            if (empty($headerMap)) {
                for ($r = 1; $r <= min(10, $highestRow); $r++) {
                    $rowCols = [];
                    for ($c = 1; $c <= $highestColumnIndex; $c++) {
                        $rawCell = trim((string)$sheet->getCellByColumnAndRow($c, $r)->getValue());
                        if (!empty($rawCell)) {
                            $cleanCell = strtolower(preg_replace('/[*()৳\-]/u', ' ', $rawCell));
                            $rowCols[$c] = trim($cleanCell);
                        }
                    }
                    if (count($rowCols) < 2) continue;
                    $combinedRowText = implode(' ', $rowCols);
                    if (Str::contains($combinedRowText, ['instruction', 'template', 'chittagong communications'])) continue;

                    foreach ($rowCols as $v) {
                        if (Str::contains($v, ['customer id', 'customer_id', 'cust id', 'client id', 'id', 'emp id', 'amount', 'paid'])) {
                            $headerRowIndex = $r;
                            $headerMap = $rowCols;
                            break 2;
                        }
                    }
                }
            }

            // Map Column Positions
            $colId = null;
            $colName = null;
            $colAddress = null;
            $colDate = null;
            $colAmount = null;
            $colMethod = null;
            $colCollector = null;
            $colReceipt = null;
            $colRemarks = null;

            foreach ($headerMap as $c => $h) {
                if ($colId === null && Str::contains($h, ['customer id', 'customer_id', 'cust id', 'client id', 'subscriber id', 'emp id', 'code', 'id'])) {
                    $colId = $c;
                } elseif ($colName === null && Str::contains($h, ['customer name', 'customer_name', 'full name', 'client name', 'name'])) {
                    $colName = $c;
                } elseif ($colAddress === null && Str::contains($h, ['address', 'add', 'location', 'customer address', 'full address'])) {
                    $colAddress = $c;
                } elseif ($colAmount === null && Str::contains($h, ['amount paid', 'amount_paid', 'collected amount', 'amount', 'paid', 'collection', 'taka', 'bill'])) {
                    $colAmount = $c;
                } elseif ($colDate === null && Str::contains($h, ['payment date', 'collection date', 'pay date', 'date', 'trx date', 'entry date'])) {
                    $colDate = $c;
                } elseif ($colMethod === null && Str::contains($h, ['payment method', 'payment_method', 'pay method', 'method', 'mode', 'type'])) {
                    $colMethod = $c;
                } elseif ($colCollector === null && Str::contains($h, ['collector name', 'collector_name', 'collector', 'collected by', 'agent'])) {
                    $colCollector = $c;
                } elseif ($colReceipt === null && Str::contains($h, ['receipt no', 'receipt_no', 'money receipt', 'receipt', 'mr no', 'mr_no', 'slip no', 'trx id', 'trxid', 'trx'])) {
                    $colReceipt = $c;
                } elseif ($colRemarks === null && Str::contains($h, ['remarks', 'remark', 'note', 'notes', 'comments', 'comment', 'desc'])) {
                    $colRemarks = $c;
                }
            }

            if ($colId === null && $colAmount === null) {
                // Fallback default: Col 1 = ID, Col 2 = Name, Col 3 = Date, Col 4 = Amount
                $colId = 1;
                $colName = 2;
                $colDate = 3;
                $colAmount = 4;
            }

            // Pre-fetch Master Customers for Instant Fast Linking
            $masterCustomers = Customer::select('id', 'customer_id', 'full_name', 'collector_name', 'customer_type', 'area_name', 'add_combined')
                ->get()
                ->keyBy(function ($c) {
                    return strtolower(trim((string)$c->customer_id));
                });

            // Load Database Areas & Active Collectors for Smart Address-to-Collector Routing
            $dbAreas = Area::pluck('name')->toArray();
            usort($dbAreas, fn($a, $b) => strlen($b) <=> strlen($a));

            $activeCollectors = Collector::with('areas')->where('status', 'active')->get();
            $areaCollectorMap = [];
            foreach ($activeCollectors as $ac) {
                foreach ($ac->areas as $ar) {
                    $areaCollectorMap[trim($ar->name)][] = $ac->name;
                }
            }

            $recordsToInsert = [];
            $totalAmount = 0.0;
            $skippedCount = 0;
            $now = Carbon::now();

            for ($r = $headerRowIndex + 1; $r <= $highestRow; $r++) {
                $rawId = $colId ? trim((string)$sheet->getCellByColumnAndRow($colId, $r)->getValue()) : '';

                // Skip Totals or blank rows
                if (empty($rawId) || strcasecmp($rawId, 'TOTALS') === 0 || strcasecmp($rawId, 'TOTAL') === 0) {
                    $skippedCount++;
                    continue;
                }

                // Extract Amount Paid
                $rawAmountVal = $colAmount ? $sheet->getCellByColumnAndRow($colAmount, $r)->getValue() : 0.0;
                $amountPaid = $this->parseNumericValue($rawAmountVal);

                if ($amountPaid <= 0.0) {
                    // Try to see if amount was 0 or just skip if completely invalid
                    $amountPaid = 0.0;
                }

                // Extract Payment Date
                $rawDateVal = $colDate ? $sheet->getCellByColumnAndRow($colDate, $r)->getValue() : null;
                $paymentDate = $this->parseDateValue($rawDateVal);

                // Extract Customer Name
                $custName = $colName ? trim((string)$sheet->getCellByColumnAndRow($colName, $r)->getValue()) : '';

                // Extract Raw Combined Address
                $rawAddress = $colAddress ? trim((string)$sheet->getCellByColumnAndRow($colAddress, $r)->getValue()) : '';

                // Extract Payment Method
                $payMethod = $colMethod ? trim((string)$sheet->getCellByColumnAndRow($colMethod, $r)->getValue()) : '';
                if (empty($payMethod)) {
                    $payMethod = 'Cash';
                }

                // Extract Collector Name (if present in file)
                $collectorName = $colCollector ? trim((string)$sheet->getCellByColumnAndRow($colCollector, $r)->getValue()) : '';

                // Extract Receipt No
                $receiptNo = $colReceipt ? trim((string)$sheet->getCellByColumnAndRow($colReceipt, $r)->getValue()) : '';

                // Extract Remarks
                $remarks = $colRemarks ? trim((string)$sheet->getCellByColumnAndRow($colRemarks, $r)->getValue()) : '';

                // Master Customer Cross-Referencing
                $idKey = strtolower($rawId);
                $master = $masterCustomers->get($idKey);
                $masterCustId = $master ? $master->id : null;
                $custType = $master ? $master->customer_type : null;
                $areaName = $master ? $master->area_name : null;

                if (empty($custName) && $master && !empty($master->full_name)) {
                    $custName = $master->full_name;
                }
                if (empty($collectorName) && $master && !empty($master->collector_name)) {
                    $collectorName = $master->collector_name;
                }
                if (empty($rawAddress) && $master && !empty($master->add_combined)) {
                    $rawAddress = $master->add_combined;
                }

                // SMART ADDRESS AUTO-DETECTION:
                // When Customer ID is not in DB or Collector is missing, parse Address to identify Area and mapped Collector!
                if (!empty($rawAddress)) {
                    $parsed = $this->parseAddressForCollector($rawAddress, $dbAreas);
                    if (empty($areaName) && !empty($parsed['area_name'])) {
                        $areaName = $parsed['area_name'];
                    }
                    if (empty($custType) && !empty($parsed['customer_type'])) {
                        $custType = $parsed['customer_type'];
                    }
                    if (empty($collectorName) && !empty($parsed['area_name']) && isset($areaCollectorMap[$parsed['area_name']])) {
                        $collectorName = implode(', ', array_unique($areaCollectorMap[$parsed['area_name']]));
                    }
                }

                if (empty($custType)) {
                    $custType = 'Analog';
                }
                if (empty($collectorName)) {
                    $collectorName = 'Unassigned';
                }

                $recordsToInsert[] = [
                    'master_customer_id' => $masterCustId,
                    'customer_id'        => $rawId,
                    'customer_name'      => $custName ?: null,
                    'customer_type'      => $custType,
                    'area_name'          => $areaName,
                    'address'            => $rawAddress ?: null,
                    'billing_month'      => $billingMonth,
                    'payment_date'       => $paymentDate,
                    'amount_paid'        => $amountPaid,
                    'payment_method'     => $payMethod,
                    'collector_name'     => $collectorName,
                    'receipt_no'         => $receiptNo ?: null,
                    'remarks'            => $remarks ?: null,
                    'created_at'         => $now,
                    'updated_at'         => $now,
                ];

                $totalAmount += $amountPaid;
            }

            if (empty($recordsToInsert)) {
                return response()->json([
                    'message' => 'No valid collection records could be found in the uploaded file.'
                ], 422);
            }

            // Save to database within Transaction
            DB::transaction(function () use ($uploadMode, $billingMonth, $recordsToInsert) {
                if ($uploadMode === 'replace') {
                    CustomerCollection::where('billing_month', $billingMonth)->delete();
                }

                foreach (array_chunk($recordsToInsert, 500) as $chunk) {
                    CustomerCollection::insert($chunk);
                }
            });

            return response()->json([
                'message' => 'Customer collection Excel file processed and saved successfully!',
                'billing_month' => $billingMonth,
                'upload_mode' => $uploadMode,
                'total_inserted' => count($recordsToInsert),
                'total_amount' => $totalAmount,
                'skipped_rows' => $skippedCount,
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Failed to process collection Excel file: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * List Customer Collections with Filtering, Search & Aggregated Metrics
     */
    public function index(Request $request)
    {
        $billingMonth = $request->input('billing_month');
        $collector = $request->input('collector_name');
        $method = $request->input('payment_method');
        $search = trim((string)$request->input('search'));
        $perPage = (int)$request->input('per_page', 25);
        if ($perPage <= 0 || $perPage > 200) $perPage = 25;

        $query = CustomerCollection::query();

        if (!empty($billingMonth) && $billingMonth !== 'ALL') {
            $query->where('billing_month', $billingMonth);
        }

        if (!empty($collector) && $collector !== 'ALL') {
            $query->where('collector_name', $collector);
        }

        if (!empty($method) && $method !== 'ALL') {
            $query->where('payment_method', $method);
        }

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('customer_id', 'LIKE', "%{$search}%")
                  ->orWhere('customer_name', 'LIKE', "%{$search}%")
                  ->orWhere('address', 'LIKE', "%{$search}%")
                  ->orWhere('area_name', 'LIKE', "%{$search}%")
                  ->orWhere('receipt_no', 'LIKE', "%{$search}%")
                  ->orWhere('collector_name', 'LIKE', "%{$search}%")
                  ->orWhere('remarks', 'LIKE', "%{$search}%");
            });
        }

        // Calculate Aggregated Metrics on the current filtered dataset
        $statsQuery = clone $query;
        $totalCollected = (float)$statsQuery->sum('amount_paid');
        $totalCount = (int)$statsQuery->count();

        // Payment Method Breakdown
        $methodStats = (clone $query)
            ->select('payment_method', DB::raw('SUM(amount_paid) as total_amount'), DB::raw('COUNT(*) as count'))
            ->groupBy('payment_method')
            ->orderByDesc('total_amount')
            ->get();

        // Collector Breakdown
        $collectorStats = (clone $query)
            ->select('collector_name', DB::raw('SUM(amount_paid) as total_amount'), DB::raw('COUNT(*) as count'))
            ->groupBy('collector_name')
            ->orderByDesc('total_amount')
            ->get();

        // Paginated Collection Records
        $collections = $query->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'collections' => $collections,
            'metrics' => [
                'total_amount' => $totalCollected,
                'total_count' => $totalCount,
                'method_stats' => $methodStats,
                'collector_stats' => $collectorStats,
                'unique_collectors' => $collectorStats->count(),
            ],
        ], 200);
    }

    /**
     * Get distinct billing months available for collections
     */
    public function months()
    {
        $collMonths = CustomerCollection::whereNotNull('billing_month')
            ->where('billing_month', '!=', '')
            ->distinct()
            ->pluck('billing_month')
            ->toArray();

        $recordMonths = CustomerMonthlyBilling::whereNotNull('billing_month')
            ->where('billing_month', '!=', '')
            ->distinct()
            ->pluck('billing_month')
            ->toArray();

        $fileMonths = ProcessedFile::whereNotNull('billing_month')
            ->where('billing_month', '!=', '')
            ->distinct()
            ->pluck('billing_month')
            ->toArray();

        $currentMonth = Carbon::now()->format('F Y');

        $allMonths = array_unique(array_merge([$currentMonth], $collMonths, $recordMonths, $fileMonths));

        // Sort months chronologically if possible
        usort($allMonths, function ($a, $b) {
            $timeA = strtotime($a) ?: 0;
            $timeB = strtotime($b) ?: 0;
            return $timeB <=> $timeA;
        });

        // Also get unique collectors for dropdown
        $collectors = CustomerCollection::whereNotNull('collector_name')
            ->where('collector_name', '!=', '')
            ->distinct()
            ->orderBy('collector_name')
            ->pluck('collector_name')
            ->toArray();

        // Unique payment methods
        $methods = CustomerCollection::whereNotNull('payment_method')
            ->where('payment_method', '!=', '')
            ->distinct()
            ->orderBy('payment_method')
            ->pluck('payment_method')
            ->toArray();

        return response()->json([
            'months' => array_values($allMonths),
            'collectors' => array_values($collectors),
            'methods' => array_values($methods),
            'current_month' => $currentMonth,
        ], 200);
    }

    /**
     * Delete a single collection item
     */
    public function destroy($id)
    {
        $record = CustomerCollection::findOrFail($id);
        $record->delete();

        return response()->json([
            'message' => 'Collection record deleted successfully.',
            'id' => $id,
        ], 200);
    }

    /**
     * Clear all collections for a specific billing month
     */
    public function clearMonth(Request $request)
    {
        $request->validate([
            'billing_month' => 'required|string',
        ]);

        $month = trim($request->input('billing_month'));
        $deleted = CustomerCollection::where('billing_month', $month)->delete();

        return response()->json([
            'message' => "Successfully cleared {$deleted} collection records for {$month}.",
            'deleted_count' => $deleted,
        ], 200);
    }

    /**
     * Export filtered collections to Excel
     */
    public function export(Request $request)
    {
        $billingMonth = $request->input('billing_month');
        $collector = $request->input('collector_name');
        $method = $request->input('payment_method');
        $search = trim((string)$request->input('search'));

        $query = CustomerCollection::query();

        if (!empty($billingMonth) && $billingMonth !== 'ALL') {
            $query->where('billing_month', $billingMonth);
        }
        if (!empty($collector) && $collector !== 'ALL') {
            $query->where('collector_name', $collector);
        }
        if (!empty($method) && $method !== 'ALL') {
            $query->where('payment_method', $method);
        }
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('customer_id', 'LIKE', "%{$search}%")
                  ->orWhere('customer_name', 'LIKE', "%{$search}%")
                  ->orWhere('receipt_no', 'LIKE', "%{$search}%")
                  ->orWhere('collector_name', 'LIKE', "%{$search}%")
                  ->orWhere('remarks', 'LIKE', "%{$search}%");
            });
        }

        $records = $query->orderByDesc('payment_date')->orderByDesc('id')->get();

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Noto Sans Bengali');
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Collection Report');

        $titleMonth = (!empty($billingMonth) && $billingMonth !== 'ALL') ? $billingMonth : 'All Months';
        $sheet->setCellValue('A1', "CUSTOMER COLLECTION LOGS - {$titleMonth}");
        $sheet->mergeCells('A1:I1');
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(28);

        $headers = ['SL', 'Customer ID', 'Customer Name', 'Address', 'Billing Month', 'Payment Date', 'Amount (৳)', 'Method', 'Collector', 'Receipt No', 'Remarks'];
        $sheet->fromArray([$headers], null, 'A3');
        $sheet->getStyle('A3:K3')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '059669']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $rows = [];
        $sl = 1;
        $totalAmount = 0;
        foreach ($records as $rec) {
            $dateStr = $rec->payment_date ? Carbon::parse($rec->payment_date)->format('Y-m-d') : '';
            $rows[] = [
                $sl++,
                $rec->customer_id,
                $rec->customer_name ?: 'N/A',
                $rec->address ?: '',
                $rec->billing_month,
                $dateStr,
                $rec->amount_paid,
                $rec->payment_method,
                $rec->collector_name,
                $rec->receipt_no ?: '',
                $rec->remarks ?: '',
            ];
            $totalAmount += $rec->amount_paid;
        }

        if (!empty($rows)) {
            $sheet->fromArray($rows, null, 'A4');
        }

        $lastRow = 3 + count($rows);
        $totalRow = $lastRow + 1;
        $sheet->setCellValue("F{$totalRow}", 'TOTAL:');
        $sheet->setCellValue("G{$totalRow}", $totalAmount);
        $sheet->getStyle("F{$totalRow}:G{$totalRow}")->applyFromArray([
            'font' => ['bold' => true],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
        ]);
        $sheet->getStyle("G4:G{$totalRow}")->getNumberFormat()->setFormatCode('#,##0.00');

        foreach (range('A', 'K') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $safeMonth = Str::slug($titleMonth);
        $fileName = "Collection_Report_{$safeMonth}.xlsx";

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Smart Address parser to detect Area and Customer Type from combined address
     */
    private function parseAddressForCollector(string $address, array $areasList): array
    {
        $cleanAddr = trim($address);
        $normalizedAddr = preg_replace('/[^a-z0-9]/i', '', $cleanAddr);

        $areaName = '';
        foreach ($areasList as $aName) {
            if (stripos($cleanAddr, $aName) !== false) {
                $areaName = $aName;
                break;
            }
            $normArea = preg_replace('/[^a-z0-9]/i', '', $aName);
            if (!empty($normArea) && stripos($normalizedAddr, $normArea) !== false) {
                $areaName = $aName;
                break;
            }
        }

        $customerType = (stripos($cleanAddr, 'digital') !== false) ? 'Digital' : 'Analog';

        return [
            'area_name' => $areaName,
            'customer_type' => $customerType,
        ];
    }

    /**
     * Parse numeric values safely
     */
    private function parseNumericValue($value): float
    {
        if (is_numeric($value)) {
            return (float)$value;
        }
        if (empty($value)) {
            return 0.0;
        }
        $cleaned = preg_replace('/[^0-9.-]/', '', (string)$value);
        return is_numeric($cleaned) ? (float)$cleaned : 0.0;
    }

    /**
     * Parse date values (Excel serial number or date strings)
     */
    private function parseDateValue($value): ?string
    {
        if (empty($value)) {
            return Carbon::now()->format('Y-m-d H:i:s');
        }

        if (is_numeric($value)) {
            try {
                $dt = ExcelDate::excelToDateTimeObject((float)$value);
                return Carbon::instance($dt)->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                // Ignore and try standard string parsing
            }
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return Carbon::now()->format('Y-m-d H:i:s');
        }
    }

    /**
     * Collector Target vs Collection Achievement Report
     */
    public function getAchievementReport(Request $request)
    {
        $billingMonth = trim((string)$request->input('billing_month'));

        $user = $request->user();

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
        if (empty($billingMonth)) {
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
                $name = trim((string)$item->collector_name);
                return empty($name) ? 'Unassigned / Unmapped' : $name;
            });

        // 2. Fetch Collection Metrics per Collector (EasyEBilling: email match first, then address/area -> assigned collector + legacy CustomerCollection)
        $attributionCtx = EasyEBillingCollection::buildAttributionContext();
        $collectorNameToEmail = $attributionCtx['name_to_email'];
        $canonicalNamesByLower = $attributionCtx['canonical_names'];
        foreach ($targetRecords->keys() as $tName) {
            $canonicalNamesByLower[strtolower($tName)] = $tName;
        }

        $collectionStats = []; // keyed by canonical collector name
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
                $amt = (float)$ebRow->amount;
                $isCash = strcasecmp((string)($ebRow->method ?: 'CASH'), 'CASH') === 0;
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
            $rawName = trim((string)$legRow->collector_name);
            $name = empty($rawName) ? 'Unassigned / Unmapped' : $rawName;
            $mappedEmail = $collectorNameToEmail[strtolower($name)] ?? null;
            $addCollectionStat(
                $name,
                (float)$legRow->sum_collected,
                (int)$legRow->total_receipts,
                (float)$legRow->cash_collected,
                (float)$legRow->other_collected,
                $mappedEmail,
                false
            );
        }

        // 3. Merge all unique collectors
        $allCollectors = array_unique(array_merge(
            $targetRecords->keys()->toArray(),
            array_keys($collectionStats)
        ));

        // Sort alphabetically but put 'Unassigned' at end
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

            $target = $tObj ? (float)$tObj->sum_target : 0.0;
            $actualBill = $tObj ? (float)$tObj->sum_actual_bill : 0.0;
            $duesHalf = $tObj ? (float)$tObj->sum_fifty_percent : 0.0;
            $collected = $cObj ? (float)$cObj['sum_collected'] : 0.0;
            $cashCollected = $cObj ? (float)$cObj['cash_collected'] : 0.0;
            $otherCollected = $cObj ? (float)$cObj['other_collected'] : 0.0;
            $areaRoutedAmount = $cObj ? (float)$cObj['area_routed_amount'] : 0.0;
            $areaRoutedCount = $cObj ? (int)$cObj['area_routed_count'] : 0;
            $custCount = $tObj ? (int)$tObj->total_customers : 0;
            $recCount = $cObj ? (int)$cObj['total_receipts'] : 0;
            $mappedEmail = $cObj['collector_email'] ?? ($collectorNameToEmail[strtolower($name)] ?? null);
            $isUnmappedEmail = $cObj ? (bool)$cObj['is_unmapped_email'] : false;

            $achievedPct = ($target > 0)
                ? round(($collected / $target) * 100, 2)
                : ($collected > 0 ? 100.0 : 0.0);

            $remaining = max(0.0, $target - $collected);
            $surplus = max(0.0, $collected - $target);

            // Performance Status classification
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

        // Find top performer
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

        return response()->json([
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
        ], 200);
    }

    /**
     * Export Target vs Collection Achievement Report to Excel
     */
    public function exportAchievementReport(Request $request)
    {
        $billingMonth = trim((string)$request->input('billing_month'));
        if (empty($billingMonth)) {
            $billingMonth = CustomerMonthlyBilling::whereNotNull('billing_month')
                ->where('billing_month', '!=', '')
                ->orderByDesc('id')
                ->value('billing_month') ?? Carbon::now()->format('F Y');
        }

        $reportData = $this->getAchievementReport($request)->getData();
        $collectors = $reportData->collectors ?? [];
        $summary = $reportData->summary ?? null;

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Noto Sans Bengali');
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Achievement Report');

        // Header Title Banner
        $sheet->setCellValue('A1', "COLLECTOR TARGET VS COLLECTION ACHIEVEMENT REPORT - {$billingMonth}");
        $sheet->mergeCells('A1:I1');
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF'], 'name' => 'Noto Sans Bengali'],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(30);

        // Sub-banner Overall Summary
        $overallPct = $summary ? $summary->achievement_percentage : 0;
        $sheet->setCellValue('A2', "OVERALL TEAM ACHIEVEMENT: {$overallPct}% | Total Target: ৳" . number_format($summary->total_target ?? 0, 2) . " | Total Collected: ৳" . number_format($summary->total_collected ?? 0, 2));
        $sheet->mergeCells('A2:I2');
        $sheet->getStyle('A2')->applyFromArray([
            'font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => 'F1F5F9'], 'name' => 'Noto Sans Bengali'],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(22);

        // Table Column Headers (Row 4)
        $headers = ['Rank', 'Collector Name', 'Customers', 'Receipts', 'Assigned Target (৳)', 'Collected Amount (৳)', 'Achievement (%)', 'Remaining Due (৳)', 'Performance Status'];
        $sheet->fromArray([$headers], null, 'A4');
        $sheet->getStyle('A4:I4')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF'], 'name' => 'Noto Sans Bengali'],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '059669']], // Emerald
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(4)->setRowHeight(26);

        $rows = [];
        $rank = 1;
        foreach ($collectors as $c) {
            $rows[] = [
                $rank++,
                $c->collector_name,
                $c->customer_count,
                $c->receipt_count,
                $c->target_amount,
                $c->collected_amount,
                $c->achievement_percentage . '%',
                $c->remaining_amount,
                $c->status,
            ];
        }

        if (!empty($rows)) {
            $sheet->fromArray($rows, null, 'A5');
        }

        $endRow = 4 + count($rows);
        $totalRow = $endRow + 1;

        // Grand Total Row
        $sheet->setCellValue("B{$totalRow}", 'GRAND TOTAL');
        $sheet->setCellValue("C{$totalRow}", $summary->total_customers ?? 0);
        $sheet->setCellValue("D{$totalRow}", $summary->total_receipts ?? 0);
        $sheet->setCellValue("E{$totalRow}", $summary->total_target ?? 0);
        $sheet->setCellValue("F{$totalRow}", $summary->total_collected ?? 0);
        $sheet->setCellValue("G{$totalRow}", ($summary->achievement_percentage ?? 0) . '%');
        $sheet->setCellValue("H{$totalRow}", $summary->remaining_amount ?? 0);
        $sheet->setCellValue("I{$totalRow}", ($summary->achievement_percentage >= 100) ? 'ACHIEVED' : 'IN PROGRESS');

        $sheet->getStyle("A{$totalRow}:I{$totalRow}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 11],
            'borders' => [
                'top' => ['borderStyle' => Border::BORDER_THIN],
                'bottom' => ['borderStyle' => Border::BORDER_DOUBLE],
            ],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
        ]);

        // Formats
        $sheet->getStyle("E5:F{$totalRow}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("H5:H{$totalRow}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("A5:A{$endRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("C5:D{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("G5:G{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("I5:I{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        foreach (range('A', 'I') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $safeMonth = Str::slug($billingMonth);
        $fileName = "Target_vs_Achievement_{$safeMonth}.xlsx";

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Get saved EasyEBilling Area Wise Collection records & Collected-By summary for a date range.
     */
    public function getEasyebillingCollections(Request $request)
    {
        [$fromYmd, $toYmd] = $this->normalizeDateRange(
            $request->input('from'),
            $request->input('to')
        );

        $payload = $this->buildEasyebillingPayload(
            $fromYmd,
            $toYmd,
            $request->input('collected_by'),
            $request->input('method'),
            $request->input('search')
        );

        return response()->json(array_merge(['success' => true], $payload), 200);
    }

    /**
     * Fetch live collection records from EasyEBilling (/area_wise_collection_report)
     * with Country=Bangladesh (BD) and Collector=Select Collector (-1),
     * then upsert into easyebilling_collections preserving any user-edited Method values.
     */
    public function syncEasyebillingCollections(Request $request, EasyEBillingService $billingService)
    {
        [$fromYmd, $toYmd] = $this->normalizeDateRange(
            $request->input('from'),
            $request->input('to')
        );

        try {
            $fetched = $billingService->fetchAreaWiseCollectionReport(
                $fromYmd,
                $toYmd,
                'BD',
                '-1',
                '-1'
            );

            $records = $fetched['records'] ?? [];
            $insertedCount = 0;
            $updatedCount = 0;
            $now = Carbon::now();

            if (!empty($records)) {
                $ebIds = array_values(array_unique(array_filter(array_column($records, 'easyebilling_id'))));
                $existingIds = [];
                foreach (array_chunk($ebIds, 500) as $chunk) {
                    $found = EasyEBillingCollection::whereIn('easyebilling_id', $chunk)
                        ->pluck('id', 'easyebilling_id')
                        ->toArray();
                    $existingIds = $existingIds + $found;
                }

                $toInsert = [];
                $toUpdate = [];

                foreach ($records as $rec) {
                    $ebId = $rec['easyebilling_id'];
                    if (isset($existingIds[$ebId])) {
                        $toUpdate[] = $rec;
                    } else {
                        $toInsert[] = array_merge($rec, [
                            'method' => 'CASH',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }

                DB::transaction(function () use ($toInsert, $toUpdate, $now, &$insertedCount, &$updatedCount) {
                    foreach (array_chunk($toInsert, 500) as $chunk) {
                        EasyEBillingCollection::insert($chunk);
                        $insertedCount += count($chunk);
                    }

                    foreach ($toUpdate as $rec) {
                        EasyEBillingCollection::where('easyebilling_id', $rec['easyebilling_id'])
                            ->update([
                                'customer_id' => $rec['customer_id'],
                                'customer_name' => $rec['customer_name'],
                                'address' => $rec['address'],
                                'area_name' => $rec['area_name'],
                                'collected_date_label' => $rec['collected_date_label'],
                                'collected_at' => $rec['collected_at'],
                                'collection_date' => $rec['collection_date'],
                                'amount' => $rec['amount'],
                                'collected_by' => $rec['collected_by'],
                                'cas' => $rec['cas'],
                                'box' => $rec['box'],
                                'inv_no' => $rec['inv_no'],
                                'unique_code' => $rec['unique_code'],
                                'updated_at' => $now,
                            ]);
                        $updatedCount++;
                    }
                });
            }

            $payload = $this->buildEasyebillingPayload(
                $fromYmd,
                $toYmd,
                $request->input('collected_by'),
                $request->input('method'),
                $request->input('search')
            );

            return response()->json(array_merge([
                'success' => true,
                'message' => count($records) > 0
                    ? "Synced " . count($records) . " collections from EasyEBilling ({$insertedCount} new, {$updatedCount} updated)."
                    : "No collection records found on EasyEBilling for {$fromYmd} to {$toYmd}.",
                'sync_stats' => [
                    'fetched' => count($records),
                    'inserted' => $insertedCount,
                    'updated' => $updatedCount,
                    'reported_total_collection' => $fetched['total_collection'] ?? 0,
                ],
            ], $payload), 200);
        } catch (EasyEBillingVerificationRequiredException $e) {
            return response()->json([
                'success' => false,
                'verification_required' => true,
                'verification' => $e->getVerificationInfo(),
                'message' => $e->getMessage(),
            ], 428);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to sync collections from EasyEBilling: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update the editable payment Method of a synced EasyEBilling collection row.
     */
    public function updateEasyebillingMethod(Request $request, $id)
    {
        $request->validate([
            'method' => 'required|string|max:50',
        ]);

        $record = EasyEBillingCollection::findOrFail($id);
        $method = trim((string)$request->input('method'));
        if ($method === '' || strcasecmp($method, 'cash') === 0) {
            $method = 'CASH';
        }

        $record->method = $method;
        $record->save();

        $response = [
            'success' => true,
            'message' => "Method updated to {$method}.",
            'record' => $record,
        ];

        if ($request->filled('from') || $request->filled('to')) {
            [$fromYmd, $toYmd] = $this->normalizeDateRange(
                $request->input('from'),
                $request->input('to')
            );
            $payload = $this->buildEasyebillingPayload(
                $fromYmd,
                $toYmd,
                $request->input('collected_by'),
                $request->input('method_filter'),
                $request->input('search')
            );
            $response = array_merge($response, $payload);
        }

        return response()->json($response, 200);
    }

    /**
     * Export EasyEBilling Collection Summary & Collection Details (with Method) to Excel.
     */
    public function exportEasyebillingCollections(Request $request)
    {
        [$fromYmd, $toYmd] = $this->normalizeDateRange(
            $request->input('from'),
            $request->input('to')
        );

        $payload = $this->buildEasyebillingPayload(
            $fromYmd,
            $toYmd,
            $request->input('collected_by'),
            $request->input('method'),
            $request->input('search')
        );

        $summaryRows = $payload['summary_by_collector'];
        $detailRows = $payload['records'];
        $metrics = $payload['metrics'];

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Noto Sans Bengali');

        // Sheet 1: Collection Summary (Collected By)
        $summarySheet = $spreadsheet->getActiveSheet();
        $summarySheet->setTitle('Collection Summary');

        $summarySheet->setCellValue('A1', "COLLECTION SUMMARY (COLLECTED BY) - {$fromYmd} TO {$toYmd}");
        $summarySheet->mergeCells('A1:J1');
        $summarySheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $summarySheet->getRowDimension(1)->setRowHeight(28);

        $summaryHeaders = ['SL', 'Collector Name', 'Collected By (Email)', 'Receipts', 'CASH Amount', 'Other Methods', 'Total Amount', 'Received Cash', 'Receive Status', 'Share (%)'];
        $summarySheet->fromArray([$summaryHeaders], null, 'A3');
        $summarySheet->getStyle('A3:J3')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '059669']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $sRows = [];
        $sl = 1;
        $totalCash = 0.0;
        $totalOther = 0.0;
        $totalReceivedCash = 0.0;
        foreach ($summaryRows as $s) {
            $recCash = (float)($s['received_cash'] ?? 0);
            $statusLabel = !empty($s['is_received']) ? 'Received' : 'Pending';
            $sRows[] = [
                $sl++,
                $s['collector_name'] ?: 'Unmapped',
                $s['collected_by'],
                $s['receipts_count'],
                $s['cash_amount'],
                $s['other_amount'],
                $s['total_amount'],
                $recCash,
                $statusLabel,
                $s['share_percent'] . '%',
            ];
            $totalCash += $s['cash_amount'];
            $totalOther += $s['other_amount'];
            $totalReceivedCash += $recCash;
        }
        if (!empty($sRows)) {
            $summarySheet->fromArray($sRows, null, 'A4');
        }

        $sTotalRow = 4 + count($sRows);
        $summarySheet->setCellValue("C{$sTotalRow}", 'GRAND TOTAL');
        $summarySheet->setCellValue("D{$sTotalRow}", $metrics['total_count']);
        $summarySheet->setCellValue("E{$sTotalRow}", $totalCash);
        $summarySheet->setCellValue("F{$sTotalRow}", $totalOther);
        $summarySheet->setCellValue("G{$sTotalRow}", $metrics['total_amount']);
        $summarySheet->setCellValue("H{$sTotalRow}", $totalReceivedCash);
        $summarySheet->setCellValue("I{$sTotalRow}", '');
        $summarySheet->setCellValue("J{$sTotalRow}", '100%');
        $summarySheet->getStyle("A{$sTotalRow}:J{$sTotalRow}")->applyFromArray([
            'font' => ['bold' => true],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
        ]);
        $summarySheet->getStyle("E4:H{$sTotalRow}")->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (range('A', 'J') as $col) {
            $summarySheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Sheet 2: Collection Details (with Method column)
        $detailSheet = $spreadsheet->createSheet();
        $detailSheet->setTitle('Collection Details');

        $detailSheet->setCellValue('A1', "COLLECTION DETAILS - {$fromYmd} TO {$toYmd}");
        $detailSheet->mergeCells('A1:I1');
        $detailSheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $detailSheet->getRowDimension(1)->setRowHeight(28);

        $detailHeaders = ['SL', 'ID', 'Date', 'Name', 'Address', 'Amount (৳)', 'Method', 'Collected By', 'Receipt Code'];
        $detailSheet->fromArray([$detailHeaders], null, 'A3');
        $detailSheet->getStyle('A3:I3')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '059669']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $dRows = [];
        $dSl = 1;
        foreach ($detailRows as $rec) {
            $dRows[] = [
                $dSl++,
                $rec->customer_id,
                $rec->collected_date_label ?: ($rec->collection_date ? $rec->collection_date->format('Y-m-d') : ''),
                $rec->customer_name ?: '',
                $rec->address ?: '',
                $rec->amount,
                $rec->method ?: 'CASH',
                $rec->collected_by,
                $rec->unique_code ?: '',
            ];
        }
        if (!empty($dRows)) {
            $detailSheet->fromArray($dRows, null, 'A4');
        }

        $dTotalRow = 4 + count($dRows);
        $detailSheet->setCellValue("E{$dTotalRow}", 'TOTAL:');
        $detailSheet->setCellValue("F{$dTotalRow}", $metrics['filtered_amount']);
        $detailSheet->getStyle("E{$dTotalRow}:F{$dTotalRow}")->applyFromArray([
            'font' => ['bold' => true],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
        ]);
        $detailSheet->getStyle("F4:F{$dTotalRow}")->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (range('A', 'I') as $col) {
            $detailSheet->getColumnDimension($col)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);
        $writer = new Xlsx($spreadsheet);
        $fileName = "EasyEBilling_Collection_Report_{$fromYmd}_to_{$toYmd}.xlsx";

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Normalize incoming from/to dates to [YYYY-MM-DD, YYYY-MM-DD] in chronological order.
     */
    private function normalizeDateRange(?string $from, ?string $to): array
    {
        $today = Carbon::now()->format('Y-m-d');
        $parseDate = function (?string $val) use ($today): string {
            $trimmed = trim((string)$val);
            if ($trimmed === '') {
                return $today;
            }
            try {
                return Carbon::parse($trimmed)->format('Y-m-d');
            } catch (\Throwable $e) {
                return $today;
            }
        };

        $fromYmd = $parseDate($from);
        $toYmd = $parseDate($to);

        if ($fromYmd > $toYmd) {
            return [$toYmd, $fromYmd];
        }

        return [$fromYmd, $toYmd];
    }

    /**
     * Build unified summary & filtered detail payload for EasyEBilling collections.
     */
    private function buildEasyebillingPayload(
        string $fromYmd,
        string $toYmd,
        ?string $collectedBy = null,
        ?string $method = null,
        ?string $search = null
    ): array {
        $allRecords = EasyEBillingCollection::whereBetween('collection_date', [$fromYmd, $toYmd])
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->get();

        $totalAmount = (float)$allRecords->sum('amount');
        $totalCount = $allRecords->count();

        $collectorGroups = [];
        $methodTotals = [];
        $collectorsSet = [];
        $methodsSet = [];

        foreach ($allRecords as $rec) {
            $cBy = trim((string)$rec->collected_by) ?: 'Unassigned';
            $mName = trim((string)$rec->method) ?: 'CASH';
            $amt = (float)$rec->amount;

            $collectorsSet[$cBy] = true;
            $methodsSet[$mName] = true;

            if (!isset($methodTotals[$mName])) {
                $methodTotals[$mName] = ['method' => $mName, 'count' => 0, 'total_amount' => 0.0];
            }
            $methodTotals[$mName]['count']++;
            $methodTotals[$mName]['total_amount'] += $amt;

            if (!isset($collectorGroups[$cBy])) {
                $collectorGroups[$cBy] = [
                    'collected_by' => $cBy,
                    'receipts_count' => 0,
                    'total_amount' => 0.0,
                    'cash_amount' => 0.0,
                    'cash_count' => 0,
                    'other_amount' => 0.0,
                    'other_count' => 0,
                    'methods' => [],
                ];
            }

            $collectorGroups[$cBy]['receipts_count']++;
            $collectorGroups[$cBy]['total_amount'] += $amt;

            if (strcasecmp($mName, 'CASH') === 0) {
                $collectorGroups[$cBy]['cash_amount'] += $amt;
                $collectorGroups[$cBy]['cash_count']++;
            } else {
                $collectorGroups[$cBy]['other_amount'] += $amt;
                $collectorGroups[$cBy]['other_count']++;
            }

            if (!isset($collectorGroups[$cBy]['methods'][$mName])) {
                $collectorGroups[$cBy]['methods'][$mName] = [
                    'method' => $mName,
                    'count' => 0,
                    'amount' => 0.0,
                ];
            }
            $collectorGroups[$cBy]['methods'][$mName]['count']++;
            $collectorGroups[$cBy]['methods'][$mName]['amount'] += $amt;
        }

        $collectorByEmail = Collector::whereNotNull('email')
            ->where('email', '!=', '')
            ->get(['id', 'name', 'email'])
            ->keyBy(fn($c) => strtolower(trim((string)$c->email)));

        $allReceives = EasyEBillingCollectorReceive::with('receivedBy:id,name')
            ->whereDate('from_date', '>=', $fromYmd)
            ->whereDate('to_date', '<=', $toYmd)
            ->get();

        $exactReceives = [];
        $subRangeReceivedTotals = [];
        foreach ($allReceives as $rcv) {
            $rcvFrom = $rcv->from_date ? $rcv->from_date->format('Y-m-d') : '';
            $rcvTo = $rcv->to_date ? $rcv->to_date->format('Y-m-d') : '';
            $cKey = trim((string)$rcv->collected_by);
            if ($rcvFrom === $fromYmd && $rcvTo === $toYmd) {
                $exactReceives[$cKey] = $rcv;
            }
            $subRangeReceivedTotals[$cKey] = ($subRangeReceivedTotals[$cKey] ?? 0.0) + (float)$rcv->received_cash;
        }

        $summaryByCollector = [];
        $totalCashAll = 0.0;
        $totalOtherAll = 0.0;
        $totalReceivedCashAll = 0.0;

        foreach ($collectorGroups as $group) {
            $group['total_amount'] = round($group['total_amount'], 2);
            $group['cash_amount'] = round($group['cash_amount'], 2);
            $group['other_amount'] = round($group['other_amount'], 2);
            $group['share_percent'] = $totalAmount > 0
                ? round(($group['total_amount'] / $totalAmount) * 100, 2)
                : 0.0;

            $methodBreakdown = array_values($group['methods']);
            usort($methodBreakdown, fn($a, $b) => $b['amount'] <=> $a['amount']);
            $group['methods'] = $methodBreakdown;

            $cKey = $group['collected_by'];
            $mappedCollector = $collectorByEmail->get(strtolower($cKey));
            $group['collector_id'] = $mappedCollector ? $mappedCollector->id : null;
            $group['collector_name'] = $mappedCollector ? $mappedCollector->name : null;

            $exactRcv = $exactReceives[$cKey] ?? null;
            if ($exactRcv) {
                $receivedCash = round((float)$exactRcv->received_cash, 2);
                $group['is_received'] = true;
                $group['received_cash'] = $receivedCash;
                $group['cash_difference'] = round($receivedCash - $group['cash_amount'], 2);
                $group['receive_record'] = [
                    'id' => $exactRcv->id,
                    'received_cash' => $receivedCash,
                    'difference' => round((float)$exactRcv->difference, 2),
                    'other_verified' => (bool)$exactRcv->other_verified,
                    'note' => $exactRcv->note,
                    'received_at' => $exactRcv->received_at ? $exactRcv->received_at->format('d M Y, h:i A') : null,
                    'received_by_name' => $exactRcv->receivedBy?->name,
                ];
            } else {
                $subSum = round((float)($subRangeReceivedTotals[$cKey] ?? 0.0), 2);
                $group['is_received'] = $subSum > 0;
                $group['received_cash'] = $subSum;
                $group['cash_difference'] = $subSum > 0 ? round($subSum - $group['cash_amount'], 2) : 0.0;
                $group['receive_record'] = null;
            }

            $totalCashAll += $group['cash_amount'];
            $totalOtherAll += $group['other_amount'];
            $totalReceivedCashAll += $group['received_cash'];

            $summaryByCollector[] = $group;
        }

        usort($summaryByCollector, fn($a, $b) => $b['total_amount'] <=> $a['total_amount']);

        $methodStats = array_values($methodTotals);
        usort($methodStats, fn($a, $b) => $b['total_amount'] <=> $a['total_amount']);

        $attributionCtx = EasyEBillingCollection::buildAttributionContext();
        $allRecords->each(function ($rec) use ($collectorByEmail, $attributionCtx) {
            $detectedArea = EasyEBillingCollection::detectAreaEntry($rec, $attributionCtx);
            if ($detectedArea && in_array($detectedArea['lower'], ['cmh', 'ispr'], true)) {
                $rec->setAttribute('collector_name', $detectedArea['collector_name'] ?: strtoupper($detectedArea['area_name']));
            } else {
                $mapped = $collectorByEmail->get(strtolower(trim((string)$rec->collected_by)));
                $rec->setAttribute('collector_name', $mapped ? $mapped->name : null);
            }
        });

        // Apply detail filters
        $collectedByFilter = trim((string)$collectedBy);
        $methodFilter = trim((string)$method);
        $searchFilter = strtolower(trim((string)$search));

        $filtered = $allRecords->filter(function ($rec) use ($collectedByFilter, $methodFilter, $searchFilter) {
            if ($collectedByFilter !== '' && strtoupper($collectedByFilter) !== 'ALL') {
                if (strcasecmp((string)$rec->collected_by, $collectedByFilter) !== 0) {
                    return false;
                }
            }
            if ($methodFilter !== '' && strtoupper($methodFilter) !== 'ALL') {
                if (strcasecmp((string)$rec->method, $methodFilter) !== 0) {
                    return false;
                }
            }
            if ($searchFilter !== '') {
                $haystack = strtolower(
                    ($rec->customer_id ?? '') . ' ' .
                    ($rec->customer_name ?? '') . ' ' .
                    ($rec->address ?? '') . ' ' .
                    ($rec->area_name ?? '') . ' ' .
                    ($rec->collected_by ?? '') . ' ' .
                    ($rec->collector_name ?? '') . ' ' .
                    ($rec->method ?? '') . ' ' .
                    ($rec->unique_code ?? '')
                );
                if (!str_contains($haystack, $searchFilter)) {
                    return false;
                }
            }
            return true;
        })->values();

        $availableCollectors = array_keys($collectorsSet);
        sort($availableCollectors, SORT_NATURAL | SORT_FLAG_CASE);

        $availableMethods = array_keys($methodsSet);
        sort($availableMethods, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'from' => $fromYmd,
            'to' => $toYmd,
            'records' => $filtered,
            'summary_by_collector' => $summaryByCollector,
            'available_collectors' => $availableCollectors,
            'available_methods' => $availableMethods,
            'metrics' => [
                'total_amount' => round($totalAmount, 2),
                'total_count' => $totalCount,
                'total_cash' => round($totalCashAll, 2),
                'total_other' => round($totalOtherAll, 2),
                'total_received_cash' => round($totalReceivedCashAll, 2),
                'pending_cash' => round(max(0.0, $totalCashAll - $totalReceivedCashAll), 2),
                'filtered_amount' => round((float)$filtered->sum('amount'), 2),
                'filtered_count' => $filtered->count(),
                'unique_collectors' => count($summaryByCollector),
                'method_stats' => $methodStats,
            ],
        ];
    }

    /**
     * Save or update a collector cash receive / hisab settlement for a date range.
     */
    public function saveCollectorReceive(Request $request)
    {
        $request->validate([
            'collected_by' => 'required|string|max:255',
            'from' => 'nullable|string',
            'to' => 'nullable|string',
            'received_cash' => 'required|numeric|min:0',
            'other_verified' => 'nullable|boolean',
            'note' => 'nullable|string|max:1000',
        ]);

        [$fromYmd, $toYmd] = $this->normalizeDateRange(
            $request->input('from'),
            $request->input('to')
        );

        $collectedBy = trim((string)$request->input('collected_by'));
        $receivedCash = round((float)$request->input('received_cash'), 2);
        $otherVerified = $request->boolean('other_verified', false);
        $note = trim((string)$request->input('note')) ?: null;

        // Calculate authoritative CASH and Other Methods totals for this collector in the date range
        $rows = EasyEBillingCollection::whereBetween('collection_date', [$fromYmd, $toYmd])
            ->where('collected_by', $collectedBy)
            ->get();

        $cashCollection = 0.0;
        $otherCollection = 0.0;
        foreach ($rows as $r) {
            $amt = (float)$r->amount;
            if (strcasecmp((string)($r->method ?: 'CASH'), 'CASH') === 0) {
                $cashCollection += $amt;
            } else {
                $otherCollection += $amt;
            }
        }

        $cashCollection = round($cashCollection, 2);
        $otherCollection = round($otherCollection, 2);
        $totalCollection = round($cashCollection + $otherCollection, 2);
        $difference = round($receivedCash - $cashCollection, 2);

        $record = EasyEBillingCollectorReceive::updateOrCreate(
            [
                'collected_by' => $collectedBy,
                'from_date' => $fromYmd,
                'to_date' => $toYmd,
            ],
            [
                'cash_collection' => $cashCollection,
                'other_collection' => $otherCollection,
                'total_collection' => $totalCollection,
                'received_cash' => $receivedCash,
                'difference' => $difference,
                'other_verified' => $otherVerified,
                'note' => $note,
                'received_by_user_id' => $request->user()?->id,
                'received_at' => Carbon::now(),
            ]
        );

        $payload = $this->buildEasyebillingPayload(
            $fromYmd,
            $toYmd,
            $request->input('collected_by_filter'),
            $request->input('method_filter'),
            $request->input('search')
        );

        return response()->json(array_merge([
            'success' => true,
            'message' => "Receive calculation saved for {$collectedBy}.",
            'receive_record' => $record,
        ], $payload), 200);
    }

    /**
     * Remove a collector receive / hisab record.
     */
    public function deleteCollectorReceive(Request $request, $id)
    {
        $record = EasyEBillingCollectorReceive::findOrFail($id);
        $fromYmd = $request->input('from') ?: ($record->from_date ? $record->from_date->format('Y-m-d') : null);
        $toYmd = $request->input('to') ?: ($record->to_date ? $record->to_date->format('Y-m-d') : null);
        $collectorName = $record->collected_by;
        $record->delete();

        [$normFrom, $normTo] = $this->normalizeDateRange($fromYmd, $toYmd);
        $payload = $this->buildEasyebillingPayload($normFrom, $normTo);

        return response()->json(array_merge([
            'success' => true,
            'message' => "Receive record removed for {$collectorName}.",
        ], $payload), 200);
    }
}
