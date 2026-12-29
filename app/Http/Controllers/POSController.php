<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

use App\Http\Requests;

use App\Customer;
use App\DtrPassword;
use App\Product;
use App\POS_sales;
use App\POS_soldstock;
use App\POSInventory;

use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;

use DateTime;
use DB;
use Cookie;
use Schema;

class POSController extends Controller
{
    public function __construct(){
        $this->middleware('auth', ['except' => [
            'publicFindCustomerOnly',
            'publicFindProductAutoSuggest',
            'publicFindProduct',
            'publicGetCustomersAutoSuggest',
            'savePOSentry',
            'posEntryAccess',
            'posEntryAccessVerified',
            'publicPOSentry',
            'assignShifting'
            ]
        ]);
    }

    // Builds the product dropdown options used by the sales dashboard filters, sourced from products that have expense items
    private function productFilterOptions(){
        $query = Product::select('products.id', 'products.name', 'products.sr_priority');
        if (pos_expense_items_table_exists()) {
            $query->join('pos_expense_items', 'pos_expense_items.product_id', '=', 'products.id')
                ->groupBy('products.id', 'products.name', 'products.sr_priority');
        }
        $products = $query->orderBy('products.name')->get();

        // Size variants are listed right after their product, keyed "v<variant id>".
        $variantsByProduct = [];
        if (count($products) && $this->dashboardVariantFilterReady()) {
            $productIds = [];
            foreach ($products as $product) $productIds[] = $product->id;
            $variants = DB::table('product_variants')->whereIn('product_id', $productIds)
                ->orderBy('variant_name')->get(['id', 'product_id', 'variant_name']);
            foreach ($variants as $variant) {
                $variantsByProduct[$variant->product_id][] = $variant;
            }
        }

        // No "All Products" entry: the filter is a multi-select, and selecting nothing means all products.
        $options = [];
        foreach($products as $product){
            $options[$product->id] = empty($product->sr_priority) ? $product->name : $product->name.' - '.$product->sr_priority;
            if (isset($variantsByProduct[$product->id])) {
                foreach ($variantsByProduct[$product->id] as $variant) {
                    $options['v' . $variant->id] = $product->name . ' - ' . $variant->variant_name;
                }
            }
        }
        return $options;
    }

    private function dashboardVariantFilterReady(){
        return Schema::hasTable('product_variants') && Schema::hasColumn('p_o_s_soldstocks', 'variant_id');
    }

    // Options chosen in the dashboard's multi-select product filter (product_id[]): product IDs
    // ("129", all sizes included) and size variants ("v4"). Also accepts a single product_id
    // from older links. An empty array means all products.
    private function selectedFilterProductIds(Request $request){
        $selected = [];
        foreach ((array) $request->input('product_id', []) as $value) {
            $value = trim((string) $value);
            if (preg_match('/^v(\d+)$/', $value, $m) && (int) $m[1] > 0) {
                $selected[] = 'v' . (int) $m[1];
            } elseif (ctype_digit($value) && (int) $value > 0) {
                $selected[] = (string) (int) $value;
            }
        }
        return array_values(array_unique($selected));
    }

    // Splits the filter selection into product IDs and variant IDs.
    private function splitFilterSelection(array $selected){
        $products = [];
        $variants = [];
        foreach ($selected as $value) {
            if ($value[0] === 'v') $variants[] = (int) substr($value, 1);
            else $products[] = (int) $value;
        }
        return [$products, $variants];
    }

    // Where-clause for sold-item rows (p_o_s_soldstocks under $alias): the row's product is
    // selected, or its size variant is.
    private function soldItemFilter($alias, array $selected){
        list($products, $variants) = $this->splitFilterSelection($selected);
        if (!$this->dashboardVariantFilterReady()) $variants = [];
        return function ($query) use ($alias, $products, $variants) {
            if (empty($products) && empty($variants)) {
                $query->whereRaw('1 = 0');
                return;
            }
            if (!empty($products)) $query->whereIn($alias . '.product_id', $products);
            if (!empty($variants)) $query->orWhereIn($alias . '.variant_id', $variants);
        };
    }

    // Expenses are tracked per product only, so a selected size filters by its product's expenses.
    private function expenseFilterProductIds(array $selected){
        list($products, $variants) = $this->splitFilterSelection($selected);
        if (!empty($variants) && Schema::hasTable('product_variants')) {
            foreach (DB::table('product_variants')->whereIn('id', $variants)->pluck('product_id') as $productId) {
                $products[] = (int) $productId;
            }
        }
        return array_values(array_unique($products));
    }

    public function index(Request $request){

        $date = Carbon::parse($request->ShootDateTime)->timezone('Asia/Manila');
        $date_today = $date->format('Y-m-d');
        $productId = $this->selectedFilterProductIds($request);
        // Expenses can only be attributed to a product through pos_expense_items;
        // without that table the filter has nothing to join to. See helpers.php.
        $filterExpensesByProduct = $productId && pos_expense_items_table_exists();
        $products = $this->productFilterOptions();

        $query = DB::table('p_o_s_sales as pos_s');
        if ($productId) {
            $query->join('p_o_s_soldstocks as poss', 'pos_s.id', '=', 'poss.sales_id')
                ->where($this->soldItemFilter('poss', $productId));
        }
        $total_non_tax_sales_today = $query
        ->where('pos_s.sales_date', $date_today)
        ->sum($productId ? 'poss.amount' : 'pos_s.amount_due');

        $expensesQuery = DB::table('p_o_s_expenses as exp');
        if ($filterExpensesByProduct) {
            $expensesQuery->join('pos_expense_items as pei', 'exp.id', '=', 'pei.pos_expense_id')
                ->whereIn('pei.product_id', $this->expenseFilterProductIds($productId));
        }
        $amount_expenses_today = $expensesQuery
        ->where('exp.date', $date_today)
        ->sum($filterExpensesByProduct ? 'pei.total_price' : 'exp.amount');

        $currentMonth = date('m');
        $over_all_sales = DB::table('p_o_s_sales')
        ->whereRaw('MONTH(sales_date) = ?',[$currentMonth])
        ->sum('amount_due');

        $customer_unpaid = DB::table('p_o_s_sales')
        ->whereRaw('MONTH(sales_date) = ?',[$currentMonth])
        ->where('status', 'Unpaid')
        ->Orwhere('status', 'Balanced')
        ->sum('amt_balance');

        $cash_advance = DB::table('cashadvances')
        ->whereRaw('MONTH(date) = ?',[$currentMonth])
        ->where('keys', 'ca')
        ->sum('ca_amount');
        
        $startDate = Carbon::now()->startOfMonth();
        $endDate = Carbon::now();
        $ca_expenses = DB::table('chart_accounts as ca')
        ->join('vouchers as v', 'ca.id','=','v.chart_account_id')
        ->select(DB::raw('IFNULL(SUM(debit-credit), 0) as ca_expenses'))
        // ->whereBetween('v.date',[$start, $end])
        ->whereDate('v.date', '>=', $startDate)
        ->whereDate('v.date', '<=', $endDate)
        ->where('ca.account_type_id', 9)
        ->get();

        $query = DB::table('p_o_s_sales as pos_s');
        if ($productId) {
            $query->join('p_o_s_soldstocks as poss', 'pos_s.id', '=', 'poss.sales_id')
                ->where($this->soldItemFilter('poss', $productId));
        }
        $over_all_sales = $query
        ->whereRaw('MONTH(pos_s.sales_date) = ?',[$currentMonth])
        ->sum($productId ? 'poss.amount' : 'pos_s.amount_due');
        // dd($over_all_sales);

        $over_all_no_OR_expensesQuery = DB::table('p_o_s_expenses as exp');
        if ($filterExpensesByProduct) {
            $over_all_no_OR_expensesQuery->join('pos_expense_items as pei', 'exp.id', '=', 'pei.pos_expense_id')
                ->whereIn('pei.product_id', $this->expenseFilterProductIds($productId));
        }
        $over_all_no_OR_expenses = $over_all_no_OR_expensesQuery
        ->whereRaw('MONTH(exp.date) = ?',[$currentMonth])
        ->sum($filterExpensesByProduct ? 'pei.total_price' : 'exp.amount');

        // Sales Transaction Summary
        $trans_today = POS_sales::where('sales_date', $date_today)->sum('amount_due');
        $trans_count_today = POS_sales::where('sales_date', $date_today)->count();
        
        $date_yesterday = Carbon::now()->subDays(1)->format('Y-m-d');
        $trans_count_yesterday = POS_sales::where('sales_date', $date_yesterday)->count();
        $trans_yesterday = POS_sales::where('sales_date', $date_yesterday)->sum('amount_due');

        $date_week = Carbon::now()->subDays(7)->format('Y-m-d');
        $trans_count_week = POS_sales::whereDate('sales_date', '>=', $date_week)
        ->whereDate('sales_date', '<=', $date_today)
        ->count();
        $trans_week = POS_sales::whereDate('sales_date', '>=', $date_week)
        ->whereDate('sales_date', '<=', $date_today)
        ->sum('amount_due');

        $trans_count_curr_month = POS_sales::whereRaw('MONTH(sales_date) = ?',[$currentMonth])
        ->count();
        $trans_curr_month = POS_sales::whereRaw('MONTH(sales_date) = ?',[$currentMonth])
        ->sum('amount_due');

        $currentYear = date('Y');
        $trans_count_curr_year = POS_sales::whereRaw('YEAR(sales_date) = ?',[$currentYear])
        ->count();
        $trans_curr_year = POS_sales::whereRaw('YEAR(sales_date) = ?',[$currentYear])
        ->sum('amount_due');
        // End Sales Transaction Summary

        // Top 5 Selling Products
        $sold_qty  = "(SELECT COALESCE(SUM(qty), 0) FROM p_o_s_soldstocks pos_ss where prod.id = pos_ss.product_id) + (SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_deductions od where prod.id = od.product_id) as sold_qty";
        $total_amount  = "(SELECT SUM(amount) FROM p_o_s_soldstocks pos_ss where prod.id = pos_ss.product_id) as total_amount";

        $query = DB::table('p_o_s_soldstocks as poss')
        ->join('products as prod', 'poss.product_id','=','prod.id')
        ->select(DB::raw("poss.*, prod.name, prod.sr_priority, poss.id as pro_id, $sold_qty, $total_amount"));
        if ($productId) {
            $query->where($this->soldItemFilter('poss', $productId));
        }
        $top_5_products = $query
        ->groupBy('poss.product_id')
        ->orderBy(DB::raw('SUM(poss.qty)'), 'DESC')
        ->limit(5)
        ->get();
        // End of top selling 5 products

        // Recent 5 Sales
        $sold_qty  = "(SELECT COUNT(sales_id) FROM p_o_s_soldstocks pos_ss where pos_ss.sales_id = pos_s.id) as total_item";

        $query = DB::table('p_o_s_sales as pos_s')
        ->join('p_o_s_soldstocks as pos_ss', 'pos_s.id','=','pos_ss.sales_id')
        ->leftjoin('customers as cust', 'pos_s.customer_id','=','cust.id')
        ->select(DB::raw("pos_s.*, cust.*, cust.id as cust_id, pos_s.id as id, pos_ss.sales_id as poss_sales_id, $sold_qty"));
        if ($productId) {
            $query->where($this->soldItemFilter('pos_ss', $productId));
        }
        $recent_5_sales = $query
        ->groupBy('pos_ss.sales_id')
        ->orderBy('pos_s.id', 'DESC')
        ->limit(5)
        ->get();
        // End of Recent 5 Sales

        // Top 5 Customers
        $sales_count  = "(SELECT COUNT(customer_id) FROM p_o_s_sales pos_s where pos_s.customer_id = cust.id) as total_sales_count";
        $total_sales  = "(SELECT SUM(amount_due) FROM p_o_s_sales pos_s where pos_s.customer_id = cust.id) as total_amount";

        $query = DB::table('p_o_s_sales as pos_s')
        ->join('customers as cust', 'pos_s.customer_id','=','cust.id')
        ->select(DB::raw("pos_s.*, cust.*, cust.id as cust_id, pos_s.id as id, $sales_count, $total_sales"));
        if ($productId) {
            $query->join('p_o_s_soldstocks as poss', 'pos_s.id', '=', 'poss.sales_id')
                ->where($this->soldItemFilter('poss', $productId));
        }
        $top_5_customers = $query
        ->groupBy('pos_s.customer_id')
        ->orderBy(DB::raw('COUNT(pos_s.customer_id)'), 'DESC')
        ->limit(5)
        ->get();
        // End of Top 5 Customers
        
        // for popup notification query about to out of stock products
        // Plain-product usage only: size-variant sales and orders draw from the variant's stock.
        $total_soldstock  = Product::plainSoldQtySql('prod') . " as total_soldstock";
        $total_stock  = "(SELECT SUM(added_qty) FROM inventories inv where inv.pro_id = prod.id) as total_stock";

        $popup_data = DB::table('products as prod')
        ->leftjoin('p_o_s_soldstocks as poss', 'poss.product_id','=','prod.id')
        ->select(DB::raw("poss.*, prod.*, prod.id as prod_id, poss.id as id, $total_soldstock, $total_stock"))
        ->where('inventory_status', 'Active')
        ->groupBy('prod.id')
        ->orderBy(DB::raw('prod.name'), 'ASC')
        ->get();
        // End for popup notification

        return view('point-of-sale.index', compact(
            'total_non_tax_sales_today',
            'amount_expenses_today',
            'over_all_no_OR_expenses',
            'over_all_sales',
            'ca_expenses',
            'customer_unpaid',
            'cash_advance',
            'startDate',
            'endDate',
            'trans_count_today',
            'trans_today',
            'trans_count_yesterday',
            'trans_yesterday',
            'trans_count_week',
            'trans_week',
            'trans_count_curr_month',
            'trans_curr_month',
            'trans_count_curr_year',
            'trans_curr_year',
            'top_5_products',
            'recent_5_sales',
            'top_5_customers',
            'popup_data',
            'products',
            'productId'
        ));
    }

    public function create()
    {
        return view('point-of-sale/create');
    }

    public function store(Request $request){

        // dd($request->all());

        $emp_id = auth()->user()->id;
        $comp_name = gethostname();

        if(empty($request->products)){
            return back()->with('warning','No sales to be save!');
        }

        if(empty($request->customer_id)){

            $customer = Customer::where('last_name', 'Cash')
            ->orWhere('middle_name', 'Cash')
            ->orWhere('first_name', 'Cash')
            ->orWhere('company_name', 'Cash')
            ->first();
            
                if(empty($customer)){
                    $customer = new Customer();
                    $customer->last_name = 'Cash';
                    $customer->individual = '1';
                    $customer->save();

                    $customer_id = $customer->id;
                }
            $customer_id = $customer->id;
        }else{
            $customer_id = $request->customer_id;
        }

        try {
            DB::transaction(function () use ($request, $customer_id, $emp_id, $comp_name) {
                $this->assertAvailableStock($request->products);
                $pos_sales = new POS_sales();
                $pos_sales->customer_id = $customer_id;
                $pos_sales->amount_due = $request->amount_due;
                $pos_sales->amt_balance = $request->amt_balance;
                $pos_sales->sales_date = $request->date;
                $pos_sales->status = $request->status;
                $pos_sales->emp_id = 'a-'.$emp_id;
                $pos_sales->comp_name = $comp_name;
                $pos_sales->save();
                foreach ($request->products as $product) {
                    $product['sales_id'] = $pos_sales->id;
                    $product['date'] = $request->date;
                    if (empty($product['variant_id'])) unset($product['variant_id']);
                    if (empty($product['batch_id'])) unset($product['batch_id']);
                    POS_soldstock::create($product);
                }
            });
        } catch (\RuntimeException $error) {
            return back()->with('warning', $error->getMessage());
        }
    
        return back()->with('success','Sales entry is successfully saved.');
    }

    // Adds batch_code (and batch_id when $withId) of each sold line under alias "sp".
    private function addSoldBatchColumns($query, $withId)
    {
        if (\App\ProductBatch::posBatchLinkReady() && Schema::hasTable('product_batches')) {
            $query->leftjoin('product_batches as pb', 'sp.batch_id', '=', 'pb.id')->addSelect('pb.batch_code');
            if ($withId) $query->addSelect('sp.batch_id');
        } else {
            $query->addSelect(DB::raw('NULL as batch_code'));
            if ($withId) $query->addSelect(DB::raw('NULL as batch_id'));
        }
        return $query;
    }

    public function show($id){

        $pos_records = POS_sales::findOrFail($id);
        $pos_sold_query = POS_soldstock::from('p_o_s_soldstocks as sp')
            ->leftjoin('products as p', 'sp.product_id', '=', 'p.id')
            ->select('p.name', 'sp.qty', 'sp.price')
            ->where('sp.sales_id', $id);
        if (Schema::hasTable('product_variants') && Schema::hasColumn('p_o_s_soldstocks', 'variant_id')) {
            $pos_sold_query->leftjoin('product_variants as pv', 'sp.variant_id', '=', 'pv.id')
                ->addSelect('pv.variant_name');
        } else {
            $pos_sold_query->addSelect(DB::raw('NULL as variant_name'));
        }
        $this->addSoldBatchColumns($pos_sold_query, false);
        $pos_sold_products = $pos_sold_query->get();

        $customer_id = $pos_records->customer_id;

        $customer_info = Customer::select('*')
        ->where('id', '=', $customer_id)
        ->first();

        return view('point-of-sale.show', compact('pos_records','customer_info','pos_sold_products'));
	}

    public function edit($id){

        $pos_record = POS_sales::findOrFail($id);

        $pos_sold_query = POS_soldstock::from('p_o_s_soldstocks as sp')
            ->leftjoin('products as p', 'sp.product_id', '=', 'p.id')
            ->select('sp.product_id', 'p.name', 'p.sr_priority', 'sp.qty', 'sp.price', 'sp.amount')
            ->where('sp.sales_id', $id)
            ->orderBy('sp.id');
        if (Schema::hasTable('product_variants') && Schema::hasColumn('p_o_s_soldstocks', 'variant_id')) {
            $pos_sold_query->leftjoin('product_variants as pv', 'sp.variant_id', '=', 'pv.id')
                ->addSelect('sp.variant_id', 'pv.variant_name');
        } else {
            $pos_sold_query->addSelect(DB::raw('NULL as variant_id'), DB::raw('NULL as variant_name'));
        }
        $this->addSoldBatchColumns($pos_sold_query, true);
        $pos_sold_products = $pos_sold_query->get();

        $customer = Customer::find($pos_record->customer_id);
        $customer_name = '';
        if($customer){
            $customer_name = trim($customer->first_name.' '.$customer->middle_name.' '.$customer->last_name.' '.$customer->company_name);
            $customer_name = preg_replace('/\s+/', ' ', $customer_name);
        }

        $amount_paid = $pos_record->status == 'Paid'
            ? (float) $pos_record->amount_due
            : max((float) $pos_record->amount_due - (float) $pos_record->amt_balance, 0);

        return view('point-of-sale.edit', compact('pos_record', 'pos_sold_products', 'customer_name', 'amount_paid'));
    }

    public function update(Request $request, $id){

        $pos_sales = POS_sales::findOrFail($id);

        $this->validate($request, [
            'date' => 'required|date',
            'products' => 'required|array',
            'products.*.product_id' => 'required',
            'products.*.qty' => 'required|numeric|min:0.01',
            'products.*.price' => 'required|numeric|min:0',
            'amount_pay' => 'numeric|min:0',
        ], [
            'products.required' => 'Please add at least one product.',
        ]);

        $customer_id = $request->customer_id;
        if(empty($customer_id)){
            $customer_id = $pos_sales->customer_id;
        }

        $amount_due = 0;
        $rows = [];
        foreach($request->products as $product){
            $qty = (float) $product['qty'];
            $price = (float) $product['price'];
            $amount = round($qty * $price, 2);
            $amount_due += $amount;
            $rows[] = [
                'sales_id' => $id,
                'product_id' => $product['product_id'],
                'variant_id' => !empty($product['variant_id']) ? (int) $product['variant_id'] : null,
                'batch_id' => !empty($product['batch_id']) ? (int) $product['batch_id'] : null,
                'qty' => $product['qty'],
                'price' => $price,
                'amount' => $amount,
                'date' => $request->date,
            ];
        }

        $amount_due = round($amount_due, 2);
        $amount_pay = (float) $request->amount_pay;
        $balance = max(round($amount_due - $amount_pay, 2), 0);

        if($balance == 0){
            $status = 'Paid';
        }elseif($amount_pay == 0){
            $status = 'Unpaid';
        }else{
            $status = 'Balanced';
        }

        try {
            DB::transaction(function() use ($pos_sales, $id, $customer_id, $amount_due, $balance, $status, $request, $rows){
                $this->assertAvailableStock($rows, $id);
                $pos_sales->customer_id = $customer_id;
                $pos_sales->amount_due = $amount_due;
                $pos_sales->amt_balance = $balance;
                $pos_sales->sales_date = $request->date;
                $pos_sales->status = $status;
                $pos_sales->save();

                POS_soldstock::where('sales_id', $id)->delete();
                foreach($rows as $row){
                    if (empty($row['variant_id'])) unset($row['variant_id']);
                    if (empty($row['batch_id'])) unset($row['batch_id']);
                    POS_soldstock::create($row);
                }
            });
        } catch (\RuntimeException $error) {
            return back()->withInput()->with('warning', $error->getMessage());
        }

        return redirect('point-of-sale/reports')->with('success', 'Sales record has been successfully updated.');
    }

    public function reports(Request $request)
    {
        $search_cust_name = trim((string) $request->input('search_cust_name', ''));
        $start = trim((string) $request->input('date_from', ''));
        $end = trim((string) $request->input('date_to', ''));
        $viewstatus = trim((string) $request->input('viewstatus', ''));
        if (!in_array($viewstatus, ['', 'Paid', 'Balanced', 'Unpaid'], true)) {
            $viewstatus = '';
        }

        $posQuery = DB::table('p_o_s_sales as s')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->select(DB::raw(
                "'POS' as source, CAST(s.id AS CHAR) as reference_number, " .
                "TRIM(CONCAT(COALESCE(c.company_name, ''), ' ', COALESCE(c.first_name, ''), ' ', " .
                "COALESCE(c.middle_name, ''), ' ', COALESCE(c.last_name, ''))) as customer_name, " .
                "s.amount_due as amount_due, DATE(s.sales_date) as transaction_date, " .
                "s.status as status_label, COALESCE(s.amt_balance, 0) as balance, " .
                "s.id as pos_id, NULL as app_order_id"
            ));

        $includeAppOrders = Schema::hasTable('botkeeping_orders') &&
            Schema::hasColumn('botkeeping_orders', 'firestore_order_id') &&
            Schema::hasColumn('botkeeping_orders', 'order_number') &&
            Schema::hasColumn('botkeeping_orders', 'customer_name') &&
            Schema::hasColumn('botkeeping_orders', 'total') &&
            Schema::hasColumn('botkeeping_orders', 'fulfillment') &&
            Schema::hasColumn('botkeeping_orders', 'status') &&
            Schema::hasColumn('botkeeping_orders', 'ordered_at');

        $appQuery = null;
        if ($includeAppOrders) {
            $completionDate = Schema::hasColumn('botkeeping_orders', 'delivered_at')
                ? 'COALESCE(o.delivered_at, o.ordered_at)' : 'o.ordered_at';
            $appQuery = DB::table('botkeeping_orders as o')
                ->select(DB::raw(
                    "'App' as source, CAST(o.order_number AS CHAR) as reference_number, " .
                    "COALESCE(o.customer_name, 'Customer') as customer_name, " .
                    "o.total as amount_due, DATE(" . $completionDate . ") as transaction_date, " .
                    "CASE WHEN LOWER(o.fulfillment) = 'pickup' OR LOWER(o.status) = 'pickedup' THEN 'Paid - Picked up' " .
                    "ELSE 'Paid - Delivered' END as status_label, 0 as balance, " .
                    "NULL as pos_id, o.firestore_order_id as app_order_id"
                ))
                // Pickup completion is represented as either delivered + pickup
                // fulfillment or the legacy pickedup status.
                ->whereRaw('LOWER(o.status) IN (?, ?)', ['delivered', 'pickedup']);
        }

        if ($search_cust_name !== '') {
            $like = '%' . $search_cust_name . '%';
            $posQuery->whereRaw(
                "TRIM(CONCAT(COALESCE(c.company_name, ''), ' ', COALESCE(c.first_name, ''), ' ', " .
                "COALESCE(c.middle_name, ''), ' ', COALESCE(c.last_name, ''))) LIKE ?",
                [$like]
            );
            if ($appQuery) {
                $appQuery->where('o.customer_name', 'like', $like);
            }
        }
        if ($start !== '') {
            $posQuery->whereDate('s.sales_date', '>=', $start);
            if ($appQuery) {
                $appQuery->whereRaw('DATE(' . $completionDate . ') >= ?', [$start]);
            }
        }
        if ($end !== '') {
            $posQuery->whereDate('s.sales_date', '<=', $end);
            if ($appQuery) {
                $appQuery->whereRaw('DATE(' . $completionDate . ') <= ?', [$end]);
            }
        }
        if ($viewstatus === 'Paid') {
            $posQuery->where('s.status', 'Paid');
        } elseif (in_array($viewstatus, ['Balanced', 'Unpaid'], true)) {
            $posQuery->where('s.status', $viewstatus);
            if ($appQuery) {
                $appQuery->whereRaw('1 = 0');
            }
        }

        $posSql = $posQuery->toSql();
        $bindings = $posQuery->getBindings();
        $unionSql = $posSql;
        if ($appQuery) {
            $unionSql .= ' UNION ALL ' . $appQuery->toSql();
            $bindings = array_merge($bindings, $appQuery->getBindings());
        }

        $totals = DB::select(
            'SELECT COUNT(*) as row_count, COALESCE(SUM(amount_due), 0) as amount_due, ' .
            'COALESCE(SUM(balance), 0) as balance FROM (' . $unionSql . ') as combined_reports',
            $bindings
        );
        $overall_amount_due = isset($totals[0]) ? (float) $totals[0]->amount_due : 0;
        $overall_balanced = isset($totals[0]) ? (float) $totals[0]->balance : 0;
        $totalRows = isset($totals[0]) ? (int) $totals[0]->row_count : 0;

        $perPage = 10;
        $page = max(1, (int) $request->input('page', 1));
        $offset = ($page - 1) * $perPage;
        $rows = DB::select(
            'SELECT * FROM (' . $unionSql . ') as combined_reports ' .
            'ORDER BY transaction_date DESC, source ASC, reference_number DESC LIMIT ? OFFSET ?',
            array_merge($bindings, [$perPage, $offset])
        );
        $pos_reports = new LengthAwarePaginator(
            collect($rows), $totalRows, $perPage, $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );
        $search_cust_name = $request->input('search_cust_name', '');

        return view('point-of-sale.reports', compact(
            'pos_reports', 'search_cust_name', 'start', 'end', 'viewstatus',
            'overall_amount_due', 'overall_balanced'
        ));
    }

    public function inventory(Request $request){

        $startDate = $request->date_from;
        $endDate = $request->date_to;

        $search_products = $request->search_products;

        $total_added_qty = "(SELECT SUM(added_qty) FROM inventories inv where prod.id = inv.pro_id) as total_added_qty";
        $sold_qty  = "(SELECT COALESCE(SUM(qty), 0) FROM p_o_s_soldstocks pos_ss where prod.id = pos_ss.product_id) + (SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_deductions od where prod.id = od.product_id) as sold_qty";
        $reserved_qty = "(SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_reservations res where prod.id = res.product_id) as reserved_qty";
        
        $invData  = Product::from('products as prod')
        ->leftjoin('vendors', 'vendors.id', '=', 'prod.vendor_id')
        ->select(DB::raw("prod.*, vendors.*, prod.id as pro_id, $sold_qty, $total_added_qty, $reserved_qty"))
        ->where('prod.inventory_status', '=', 'Active')
        ->orderBy('prod.name', 'ASC')
        ->orderBy('prod.sr_priority', 'ASC')
        ->paginate(10);

        $variantStockByProduct = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('product_variants') && $invData->count()) {
            $productIds = [];
            foreach ($invData as $inventoryItem) {
                $productIds[] = $inventoryItem->pro_id;
            }
            $variants = DB::table('product_variants')
                ->whereIn('product_id', $productIds)
                ->orderBy('variant_name', 'ASC')
                ->get();
            $variantIds = [];
            foreach ($variants as $variant) {
                $variantIds[] = (int) $variant->id;
            }
            $reservedByVariant = [];
            if (!empty($variantIds)) {
                foreach (DB::table('inventory_order_reservations')->whereIn('variant_id', $variantIds)
                    ->select('variant_id', DB::raw('SUM(quantity) as quantity'))
                    ->groupBy('variant_id')->get() as $row) {
                    $reservedByVariant[(int) $row->variant_id] = (int) $row->quantity;
                }
            }
            $soldByVariant = [];
            if (Schema::hasColumn('p_o_s_soldstocks', 'variant_id') && !empty($variantIds)) {
                foreach (DB::table('p_o_s_soldstocks')->whereIn('variant_id', $variantIds)
                    ->select('variant_id', DB::raw('SUM(qty) as quantity'))
                    ->groupBy('variant_id')->get() as $row) {
                    $soldByVariant[(int) $row->variant_id] = (int) $row->quantity;
                }
            }
            foreach ($variants as $variant) {
                $variant->reserved_qty = isset($reservedByVariant[(int) $variant->id])
                    ? $reservedByVariant[(int) $variant->id] : 0;
                $variant->pos_sold_qty = isset($soldByVariant[(int) $variant->id])
                    ? $soldByVariant[(int) $variant->id] : 0;
                $variant->stock_qty = max(0, (int) $variant->stock_qty - $variant->reserved_qty - $variant->pos_sold_qty);
                $variantStockByProduct[$variant->product_id][] = $variant;
            }
        }

        $overAlltotal = DB::table('products as prod')
            ->select(DB::raw("prod.cost_price, prod.price, $sold_qty"))
            ->where('prod.inventory_status', '=', 'Active')
            ->get();

        $total_cost_price = 0;
        $total_selling_price = 0;
        $total_profit = 0;
        $overall_total_profit = 0;

        foreach($overAlltotal as $value){

            $total_cost_price = $total_cost_price + $value->cost_price;
            $total_selling_price = $total_selling_price + $value->price;
            $total_profit = $total_profit + ($value->price - $value->cost_price);
            $overall_total_profit = $overall_total_profit + ($value->sold_qty * ($value->price - $value->cost_price));
        }
        // dd($overall_total_profit);
        return view('point-of-sale.inventory', compact(
            'invData',
            'variantStockByProduct',
            // 'inventory_status',
            'search_products',
            'total_cost_price',
            'total_selling_price',
            'total_profit',
            'overall_total_profit',
            'startDate',
            'endDate'

        ))->with('i', ($request->input('page', 1) - 1) * 5);
    }

    public function inventoryDateRange(Request $request){

        $startDate = $request->date_from;
        $endDate = $request->date_to;

        $search_products = $request->search_products;
        
        $total_cost_price = 0;
        $total_selling_price = 0;
        $total_profit = 0;
        $overall_total_profit = 0;

        $sold_qty  = "(SELECT COALESCE(SUM(qty), 0) FROM p_o_s_soldstocks pos_ss where prod.id = pos_ss.product_id AND pos_ss.date BETWEEN '$startDate' AND '$endDate') + (SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_deductions od where prod.id = od.product_id AND DATE(od.created_at) BETWEEN '$startDate' AND '$endDate') as sold_qty";
        $total_added_qty = "(SELECT SUM(added_qty) FROM inventories inv where prod.id = inv.pro_id) as total_added_qty";
        $reserved_qty = "(SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_reservations res where prod.id = res.product_id) as reserved_qty";

        $invData  = Product::from('products as prod')
        ->select(DB::raw("prod.*, prod.id as pro_id, $sold_qty, $total_added_qty, $reserved_qty"))
        ->where('prod.inventory_status', '=', "Active")
        ->orderBy('prod.name', 'ASC')
        ->paginate(10);

        $overAlltotal  = Product::from('products as prod')
        ->select(DB::raw("prod.*, prod.id as pro_id, $sold_qty, $total_added_qty, $reserved_qty"))
        ->where('prod.inventory_status', '=', "Active")
        ->orderBy('prod.name', 'ASC')
        ->get();

        foreach($overAlltotal as $value){

            $total_cost_price = $total_cost_price + $value->cost_price;
            $total_selling_price = $total_selling_price + $value->price;
            $total_profit = $total_profit + ($value->price - $value->cost_price);
            $overall_total_profit = $overall_total_profit + ($value->sold_qty * ($value->price - $value->cost_price));
        }

       return view('point-of-sale.inventory', compact(
            'invData',
            'search_products',
            // 'inventory_status',
            'total_cost_price',
            'total_selling_price',
            'total_profit',
            'overall_total_profit',
            'startDate',
            'endDate'

        ))->with('i', ($request->input('page', 1) - 1) * 5);
    }

    public function searchFilter(Request $request){
        
        $startDate = $request->date_from;
        $endDate = $request->date_to;

        $search_products = $request->search_products;

        $total_added_qty = "(SELECT SUM(added_qty) FROM inventories inv where prod.id = inv.pro_id) as total_added_qty";
        $sold_qty  = "(SELECT COALESCE(SUM(qty), 0) FROM p_o_s_soldstocks pos_ss where prod.id = pos_ss.product_id) + (SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_deductions od where od.product_id = prod.id) as sold_qty";
        $reserved_qty = "(SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_reservations res where res.product_id = prod.id) as reserved_qty";
        
        $invData  = Product::from('products as prod')
        ->leftjoin('vendors', 'vendors.id', '=', 'prod.vendor_id')
        ->select(DB::raw("prod.*, vendors.*, prod.id as pro_id, $sold_qty, $total_added_qty, $reserved_qty"))
        ->where('prod.name', 'LIKE', "%$search_products%")
        ->where('prod.inventory_status', '=', 'Active')
        ->orderBy('prod.name', 'ASC')
        ->orderBy('prod.sr_priority', 'ASC')
        ->paginate(10);

        $overAlltotal  = Product::from('products as prod')
        ->leftjoin('vendors', 'vendors.id', '=', 'prod.vendor_id')
        ->select(DB::raw("prod.*, vendors.*, prod.id as pro_id, $sold_qty, $total_added_qty, $reserved_qty"))
        ->where('prod.name', 'LIKE', "%$search_products%")
        ->where('prod.inventory_status', '=', 'Active')
        ->orderBy('prod.name', 'ASC')
        ->orderBy('prod.sr_priority', 'ASC')
        ->get();

        $total_cost_price = 0;
        $total_selling_price = 0;
        $total_profit = 0;
        $overall_total_profit = 0;

        foreach($overAlltotal as $value){

            $total_cost_price = $total_cost_price + $value->cost_price;
            $total_selling_price = $total_selling_price + $value->price;
            $total_profit = $total_profit + ($value->price - $value->cost_price);
            $overall_total_profit = $overall_total_profit + ($value->sold_qty * ($value->price - $value->cost_price));
        }
        // dd($overall_total_profit);
        return view('point-of-sale.inventory', compact(
            'invData',
            // 'inventory_status',
            'search_products',
            'total_cost_price',
            'total_selling_price',
            'total_profit',
            'overall_total_profit',
            'startDate',
            'endDate'

        ))->with('i', ($request->input('page', 1) - 1) * 5);
    }

    public function saveSRpriority(Request $request){

        $stock_threshold = $request->stock_threshold;
        // dd($stock_threshold);
        if(is_numeric($stock_threshold)){

            $pro_id = $request->pro_id;
            $update = Product::find($pro_id);
            $update->sr_priority = $request->sr_priority;
            $update->stock_threshold = $request->stock_threshold;
            $update->save();
    
            return back()->with('success','Stock reduction priority or Stock threshold is successfully updated');

        }else{
            
            return back()->with('warning','Stock threshold inputted is not a number. Please input in number only.');
        }
    }

    public function inventoryDetails(Request $request, $id){

        $products = Product::where('id', $id)->first();
        $profit = $products->price - $products->cost_price;

        $pos_ss_data = DB::table('p_o_s_soldstocks as pos_ss')
        ->select(DB::raw("product_id, date, qty, 0 as added_qty, 0 as cost_price, 0 as price, created_at"))
        ->where('product_id', $id);

        $inv_data = DB::table('inventories as inv')
        ->leftjoin('products as pro', 'pro.id', '=', 'inv.pro_id')
        ->select(DB::raw("inv.pro_id, inv.date, 0 as qty, inv.added_qty, pro.cost_price, pro.price, inv.created_at"))
        ->where('pro_id', $id);

        $inventory_details = $pos_ss_data->union($inv_data)
        ->orderby('date', 'ASC')
        ->orderby('created_at', 'ASC')
        ->get();

        $variantsReady = \Illuminate\Support\Facades\Schema::hasTable('product_variants');
        $variants = $variantsReady
            ? DB::table('product_variants')->where('product_id', $id)->orderBy('variant_name', 'asc')->get()
            : collect();
        $variantRestocksReady = $variantsReady &&
            \Illuminate\Support\Facades\Schema::hasTable('product_batches') &&
            \Illuminate\Support\Facades\Schema::hasColumn('product_batches', 'variant_id');
        $variantRestockColumns = [
            'pb.id', 'pb.variant_id', 'pv.variant_name', 'pb.original_qty',
            'pb.received_date', 'pb.batch_code', 'pb.expiry_date', 'pb.note',
        ];
        if ($variantRestocksReady && \Illuminate\Support\Facades\Schema::hasColumn('product_batches', 'added_by_name')) {
            $variantRestockColumns[] = 'pb.added_by_name';
        }
        $variantRestocks = $variantRestocksReady
            ? DB::table('product_batches as pb')
                ->leftJoin('product_variants as pv', 'pv.id', '=', 'pb.variant_id')
                ->where('pb.product_id', $id)
                ->whereNotNull('pb.variant_id')
                ->select($variantRestockColumns)
                ->orderBy('pb.received_date', 'desc')
                ->orderBy('pb.id', 'desc')
                ->paginate(25, ['*'], 'variantPage')
            : null;
        $activeTab = $request->input('tab') === 'variants' ? 'variants' : 'standard';

        return view('point-of-sale.inventory-details', compact(
            'inventory_details', 'products', 'profit', 'variants',
            'variantRestocks', 'variantRestocksReady', 'activeTab'
        ));
    }

    public function paid($id){
        $paid = POS_sales::find($id)->update([
            'amt_balance' => null,
            'status' => 'Paid']
        );
        return back()->with('success', 'Paying balance is done.'); 
    }

    public function deletePos($id){

        POS_sales::where('id', $id)->delete();
        POS_soldstock::where('sales_id', $id)->delete();
        return back()->with('success','Record has been successfully deleted');
    }

    // Marks a batch as sold, which takes it off the expiry warning list. Its stock and sales are not changed.
    public function markExpiryNoticeSold($id){

        if (!\App\ProductBatch::noticeDismissReady()) {
            return back()->with('flash_message_error', 'Marking batches as sold is not configured. Run the latest migrations.');
        }

        $batch = \App\ProductBatch::findOrFail($id);
        $batch->notice_dismissed_at = date('Y-m-d H:i:s');
        $batch->notice_remarks = 'Sold';
        $batch->save();

        return back()->with('success', 'Batch ' . $batch->batch_code . ' was marked as sold.');
    }

    function findCustomerOnly(Request $request)
    {

        $s = $request->cust_name;

        if(!$s) return [];

        $customer = Customer::select('*',DB::raw('CONCAT(`first_name`," ",`middle_name`," ",`last_name`) as full_name'))
            ->where('individual', '=', 1)
            ->where(DB::raw('TRIM(CONCAT(first_name, " ", middle_name, " ", last_name))'), 'LIKE', "%$s%")
            ->first();

        if(!$customer) {

        $customer = Customer::select('*', DB::raw('company_name as full_name'))
            ->where('individual', '=', 0)
            ->where('company_name', 'LIKE', "%$s%")
            ->first();
        }
        return $customer? $customer: [];
    }

    function findProductAutoSuggest(Request $request){
        $term = trim((string) $request->input('term', ''));
        if ($term === '') return [];
        $like = '%' . $term . '%';
        // Inactive products are items not tracked in inventory (services, fees, seminars,
        // manuals); they are still sold at the POS, without a stock count.
        $products = DB::table('products')
            ->where(function ($query) use ($like, $term) {
                $query->where('name', 'like', $like)->orWhere('sr_priority', 'like', $like)->orWhere('barcode', '=', $term);
            })->orderBy('name')->orderBy('sr_priority')->limit(20)
            ->get(['id', 'name', 'price', 'sr_priority', 'barcode', 'inventory_status']);

        $nonInventory = [];
        foreach ($products as $product) {
            if ($product->inventory_status !== 'Active') $nonInventory[(int) $product->id] = true;
        }

        $response = [];
        $parentIds = [];
        foreach ($products as $product) {
            $parentIds[] = (int) $product->id;
        }

        $variants = [];
        if (Schema::hasTable('product_variants') && Schema::hasColumn('p_o_s_soldstocks', 'variant_id')) {
            $variants = DB::table('product_variants as pv')->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('p.inventory_status', 'Active')
                ->where(function ($query) use ($like, $parentIds) {
                    $query->where('pv.variant_name', 'like', $like)
                        ->orWhereRaw("CONCAT(p.name, ' - ', pv.variant_name) LIKE ?", [$like]);
                    if (!empty($parentIds)) $query->orWhereIn('p.id', $parentIds);
                })
                ->orderBy('p.name')->orderBy('pv.variant_name')->limit(100)
                ->get(['p.id', 'p.name', 'p.price as product_price', 'pv.id as variant_id', 'pv.variant_name', 'pv.price_override', 'pv.stock_qty']);
        }

        $addedByProduct = [];
        $usedByProduct = [];
        if (!empty($parentIds)) {
            foreach (DB::table('inventories')->whereIn('pro_id', $parentIds)
                ->select('pro_id', DB::raw('SUM(added_qty) as quantity'))
                ->groupBy('pro_id')->get() as $row) {
                $addedByProduct[(int) $row->pro_id] = (float) $row->quantity;
            }
            foreach (DB::table('products as prod')->whereIn('prod.id', $parentIds)
                ->select('prod.id', DB::raw(Product::plainSoldQtySql('prod') . ' as used_qty'))
                ->get() as $row) {
                $usedByProduct[(int) $row->id] = (float) $row->used_qty;
            }
        }

        $variantIds = [];
        foreach ($variants as $variant) {
            $variantIds[] = (int) $variant->variant_id;
        }
        $reservedByVariant = [];
        $soldByVariant = [];
        if (!empty($variantIds)) {
            if (Schema::hasTable('inventory_order_reservations') && Schema::hasColumn('inventory_order_reservations', 'variant_id')) {
                foreach (DB::table('inventory_order_reservations')->whereIn('variant_id', $variantIds)
                    ->select('variant_id', DB::raw('SUM(quantity) as quantity'))
                    ->groupBy('variant_id')->get() as $row) {
                    $reservedByVariant[(int) $row->variant_id] = (float) $row->quantity;
                }
            }
            foreach (DB::table('p_o_s_soldstocks')->whereIn('variant_id', $variantIds)
                ->select('variant_id', DB::raw('SUM(qty) as quantity'))
                ->groupBy('variant_id')->get() as $row) {
                $soldByVariant[(int) $row->variant_id] = (float) $row->quantity;
            }
        }

        $batchesReady = Schema::hasTable('product_batches') && \App\ProductBatch::posBatchLinkReady();
        $productsWithBatches = [];
        if ($batchesReady && !empty($parentIds)) {
            foreach (DB::table('product_batches')->whereIn('product_id', $parentIds)->whereNull('variant_id')
                ->distinct()->pluck('product_id') as $batchProductId) {
                $productsWithBatches[(int) $batchProductId] = true;
            }
        }

        foreach ($products as $product) {
            $productId = (int) $product->id;

            if (isset($nonInventory[$productId])) {
                $response[] = [
                    'id' => $productId, 'variant_id' => null,
                    'label' => $product->name,
                    'value' => $product->name,
                ];
                continue;
            }

            // The plain product is sellable alongside its size variants; its
            // stock excludes rows recorded against a variant.
            $available = (isset($addedByProduct[$productId]) ? $addedByProduct[$productId] : 0) -
                (isset($usedByProduct[$productId]) ? $usedByProduct[$productId] : 0);

            if (isset($productsWithBatches[$productId])) {
                // One entry per batch that still has stock and is not expired:
                // "Frozen Lobster - B-001 - QTY-1". The sale comes off that batch.
                $stock = \App\ProductBatch::stockFor($product->id);
                foreach ($stock['batches'] as $batch) {
                    if ($batch['qty'] <= 0 || $batch['status'] === 'Expired') continue;
                    $response[] = [
                        'id' => (int) $product->id, 'variant_id' => null,
                        'batch_id' => (int) $batch['id'], 'batch_code' => $batch['batch_code'],
                        'label' => $product->name . ' - ' . $batch['batch_code'] . ' - QTY-' . $batch['qty'],
                        'value' => $product->name . ' - ' . $batch['batch_code'],
                    ];
                }
                // Stock added before batches existed has no batch number.
                $legacyQty = min($stock['legacy_qty'], max(0, $available));
                if ($legacyQty > 0) {
                    $response[] = [
                        'id' => (int) $product->id, 'variant_id' => null,
                        'label' => $product->name . ' - No batch - QTY-' . $legacyQty,
                        'value' => $product->name,
                    ];
                }
                continue;
            }

            $response[] = [
                'id' => $productId, 'variant_id' => null,
                'label' => $product->name . ' - ' . max(0, $available) . ' in stock',
                'value' => $product->name,
            ];
        }

        foreach ($variants as $variant) {
            $variantId = (int) $variant->variant_id;
            $available = (float) $variant->stock_qty -
                (isset($soldByVariant[$variantId]) ? $soldByVariant[$variantId] : 0) -
                (isset($reservedByVariant[$variantId]) ? $reservedByVariant[$variantId] : 0);
            $response[] = [
                'id' => (int) $variant->id, 'variant_id' => $variantId,
                'variant_name' => $variant->variant_name,
                'label' => $variant->name . ' - ' . $variant->variant_name . ' - ' . max(0, $available) . ' in stock',
                'value' => $variant->name . ' - ' . $variant->variant_name,
            ];
        }
        return $response;
    }

    function findProduct(Request $request){

        $requestedVariantId = (int) $request->input('variant_id', 0);
        if ($requestedVariantId > 0) {
            if (!Schema::hasTable('product_variants') || !Schema::hasColumn('p_o_s_soldstocks', 'variant_id')) {
                return response()->json(['message' => 'Apply the latest POS variant stock migration before selling size variants.'], 409);
            }
            $productId = (int) $request->input('prod_id', 0);
            $variantQuery = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('pv.id', $requestedVariantId)
                ->where('p.inventory_status', 'Active');
            if ($productId > 0) $variantQuery->where('p.id', $productId);
            $variant = $variantQuery->first(['p.*', 'pv.id as variant_id', 'pv.variant_name', 'pv.price_override', 'pv.stock_qty']);
            if (!$variant) return [];
            $variant->pro_id = (int) $variant->id;
            $variant->available_stock = $this->posVariantAvailableStock($variant->variant_id, $variant->stock_qty);
            if ($variant->price_override !== null) $variant->price = $variant->price_override;
            return response()->json($variant);
        }

        $s = $request->s;

        $total_added_qty = "(SELECT SUM(added_qty) FROM inventories inv where prod.id = inv.pro_id) as total_added_qty";
        $sold_qty  = "(SELECT COALESCE(SUM(qty), 0) FROM p_o_s_soldstocks pos_s where prod.id = pos_s.product_id AND pos_s.variant_id IS NULL) + (SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_deductions od where prod.id = od.product_id) + (SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_reservations res where prod.id = res.product_id AND res.variant_id IS NULL) as sold_qty";

        // A specific batch picked from the suggestions: sell from that batch.
        $requestedBatchId = (int) $request->input('batch_id', 0);
        if ($requestedBatchId > 0 && !empty($request->prod_id)) {
            if (!\App\ProductBatch::posBatchLinkReady()) {
                return response()->json(['message' => 'Apply the latest POS batch migration before selling by batch.'], 409);
            }
            $batch = $this->posSellableBatch((int) $request->prod_id, $requestedBatchId);
            if (!$batch) {
                return response()->json(['message' => 'That batch is expired or no longer available. Pick another batch.'], 409);
            }
            $searchproduct = Product::from('products as prod')
                ->select(DB::raw("prod.*, prod.id as pro_id, $sold_qty, $total_added_qty"))
                ->where('prod.id', (int) $request->prod_id)
                ->where('prod.inventory_status', 'Active')
                ->first();
            if (!$searchproduct) return [];
            $searchproduct->name = trim("{$searchproduct->name}");
            $searchproduct->batch_id = (int) $batch['id'];
            $searchproduct->batch_code = $batch['batch_code'];
            $searchproduct->available_stock = min($batch['qty'], $this->posProductAvailableStock($searchproduct->id));
            return $searchproduct;
        }

        if(!empty($request->prod_id)) {

            $searchproduct  = Product::from('products as prod')
            ->select(DB::raw("prod.*, prod.id as pro_id, $sold_qty, $total_added_qty"))
            ->where('prod.id', $request->prod_id)
            ->first();

            // $searchproduct = Product::find($request->prod_id);
            if($searchproduct) {
                $searchproduct->name = trim("{$searchproduct->name}");
                $searchproduct->available_stock = $this->posProductAvailableStock($searchproduct->id);
            }

            return $searchproduct? $searchproduct: [];
        }

        if(!$s) return [];

        // $searchproduct = Product::where('name', 'LIKE', "$s%")
        $searchproduct  = Product::from('products as prod')
        ->select(DB::raw("prod.*, prod.id as pro_id, $sold_qty, $total_added_qty"))
        ->where('prod.name', 'LIKE', "$s%")
        ->orWhere('prod.barcode', $s)
        ->first();

        if ($searchproduct) {
            $searchproduct->available_stock = $this->posProductAvailableStock($searchproduct->id);
        }

        return $searchproduct? $searchproduct: [];
    }

    // A batch of the product that is not expired, with its remaining quantity
    // (ignoring one sale's rows when editing it); null when it does not qualify.
    private function posSellableBatch($productId, $batchId, $excludedSalesId = null)
    {
        foreach (\App\ProductBatch::stockFor($productId, $excludedSalesId)['batches'] as $batch) {
            if ((int) $batch['id'] === (int) $batchId) {
                return $batch['status'] === 'Expired' ? null : $batch;
            }
        }
        return null;
    }

    private function posProductAvailableStock($productId)
    {
        return max(0, Product::plainAvailableStock($productId));
    }

    private function posVariantAvailableStock($variantId, $stockQty, $excludedSalesId = null)
    {
        $sold = 0;
        if (Schema::hasColumn('p_o_s_soldstocks', 'variant_id')) {
            $soldQuery = DB::table('p_o_s_soldstocks')->where('variant_id', $variantId);
            if ($excludedSalesId !== null) $soldQuery->where('sales_id', '<>', $excludedSalesId);
            $sold = (int) $soldQuery->sum('qty');
        }
        $reserved = Schema::hasTable('inventory_order_reservations') && Schema::hasColumn('inventory_order_reservations', 'variant_id')
            ? (int) DB::table('inventory_order_reservations')->where('variant_id', $variantId)->sum('quantity') : 0;
        return max(0, (int) $stockQty - $sold - $reserved);
    }

    public function searchDateRange(Request $request){
        
        $date = Carbon::parse($request->ShootDateTime)->timezone('Asia/Manila');
        $date = $date->format('Y-m-d');

        $dateRange = trim($request->date_range);
        // dd($dateRange);
        $arrayDate = array();

        if($dateRange) { 
            $arrayDate = explode('-', $dateRange);
        }

        $startDate = date('Y-m-d', strtotime($arrayDate[0]));
        $endDate = date('Y-m-d', strtotime($arrayDate[1]));
        $productId = $this->selectedFilterProductIds($request);
        // Expenses can only be attributed to a product through pos_expense_items;
        // without that table the filter has nothing to join to. See helpers.php.
        $filterExpensesByProduct = $productId && pos_expense_items_table_exists();
        $products = $this->productFilterOptions();

        $expensesQuery = DB::table('p_o_s_expenses as exp');
        if ($filterExpensesByProduct) {
            $expensesQuery->join('pos_expense_items as pei', 'exp.id', '=', 'pei.pos_expense_id')
                ->whereIn('pei.product_id', $this->expenseFilterProductIds($productId));
        }
        $amount_expenses_today = $expensesQuery
        ->whereDate('exp.date', '>=', $startDate)
        ->whereDate('exp.date', '<=', $endDate)
        ->sum($filterExpensesByProduct ? 'pei.total_price' : 'exp.amount');

        $query = DB::table('p_o_s_sales as pos_s');
        if ($productId) {
            $query->join('p_o_s_soldstocks as poss', 'pos_s.id', '=', 'poss.sales_id')
                ->where($this->soldItemFilter('poss', $productId));
        }
        $total_non_tax_sales_today = $query
        ->whereDate('pos_s.sales_date', '>=', $startDate)
        ->whereDate('pos_s.sales_date', '<=', $endDate)
        ->sum($productId ? 'poss.amount' : 'pos_s.amount_due');

        $query = DB::table('p_o_s_sales as pos_s');
        if ($productId) {
            $query->join('p_o_s_soldstocks as poss', 'pos_s.id', '=', 'poss.sales_id')
                ->where($this->soldItemFilter('poss', $productId));
        }
        $over_all_sales = $query
        ->whereDate('pos_s.sales_date', '>=', $startDate)
        ->whereDate('pos_s.sales_date', '<=', $endDate)
        ->sum($productId ? 'poss.amount' : 'pos_s.amount_due');

        $over_all_no_OR_expensesQuery = DB::table('p_o_s_expenses as exp');
        if ($filterExpensesByProduct) {
            $over_all_no_OR_expensesQuery->join('pos_expense_items as pei', 'exp.id', '=', 'pei.pos_expense_id')
                ->whereIn('pei.product_id', $this->expenseFilterProductIds($productId));
        }
        $over_all_no_OR_expenses = $over_all_no_OR_expensesQuery
        ->whereDate('exp.date', '>=', $startDate)
        ->whereDate('exp.date', '<=', $endDate)
        ->sum($filterExpensesByProduct ? 'pei.total_price' : 'exp.amount');

        $ca_expenses = DB::table('chart_accounts as ca')
        ->join('vouchers as v', 'ca.id','=','v.chart_account_id')
        ->select(DB::raw('IFNULL(SUM(debit-credit), 0) as ca_expenses'))
        ->whereDate('v.date', '>=', $startDate)
        ->whereDate('v.date', '<=', $endDate)
        // ->whereBetween('v.date',[$startDate, $endDate])
        ->where('ca.account_type_id', 9)
        ->get();

        $customer_unpaid = DB::table('p_o_s_sales')
        ->whereDate('sales_date', '>=', $startDate)
        ->whereDate('sales_date', '<=', $endDate)
        // ->whereBetween('sales_date', array($startDate, $endDate))
        ->where('status', 'Unpaid')
        ->Orwhere('status', 'Balanced')
        ->sum('amt_balance');

        $cash_advance = DB::table('cashadvances')
        ->whereDate('date', '>=', $startDate)
        ->whereDate('date', '<=', $endDate)
        // ->whereBetween('date', array($startDate, $endDate))
        ->where('keys', 'ca')
        ->sum('ca_amount');
        // dd($cash_advance);

        $datetoday = Carbon::parse($request->ShootDateTime)->timezone('Asia/Manila');
        $date_today = $datetoday->format('Y-m-d');
        $currentMonth = date('m');

        // Sales Transaction Summary
        $trans_today = POS_sales::where('sales_date', $date_today)->sum('amount_due');
        $trans_count_today = POS_sales::where('sales_date', $date_today)->count();
        
        $date_yesterday = Carbon::now()->subDays(1)->format('Y-m-d');
        $trans_count_yesterday = POS_sales::where('sales_date', $date_yesterday)->count();
        $trans_yesterday = POS_sales::where('sales_date', $date_yesterday)->sum('amount_due');

        $date_week = Carbon::now()->subDays(7)->format('Y-m-d');
        $trans_count_week = POS_sales::whereDate('sales_date', '>=', $date_week)
        ->whereDate('sales_date', '<=', $date_today)
        ->count();
        $trans_week = POS_sales::whereDate('sales_date', '>=', $date_week)
        ->whereDate('sales_date', '<=', $date_today)
        ->sum('amount_due');

        $trans_count_curr_month = POS_sales::whereRaw('MONTH(sales_date) = ?',[$currentMonth])
        ->count();
        $trans_curr_month = POS_sales::whereRaw('MONTH(sales_date) = ?',[$currentMonth])
        ->sum('amount_due');

        $currentYear = date('Y');
        $trans_count_curr_year = POS_sales::whereRaw('YEAR(sales_date) = ?',[$currentYear])
        ->count();
        $trans_curr_year = POS_sales::whereRaw('YEAR(sales_date) = ?',[$currentYear])
        ->sum('amount_due');
        // End Sales Transaction Summary

        // Top 5 Selling Products
        $sold_qty  = "(SELECT SUM(qty) FROM p_o_s_soldstocks pos_ss where prod.id = pos_ss.product_id) as sold_qty";
        $total_amount  = "(SELECT SUM(amount) FROM p_o_s_soldstocks pos_ss where prod.id = pos_ss.product_id) as total_amount";

        $query = DB::table('p_o_s_soldstocks as poss')
        ->join('products as prod', 'poss.product_id','=','prod.id')
        ->select(DB::raw("poss.*, prod.name, prod.sr_priority, poss.id as pro_id, $sold_qty, $total_amount"));
        if ($productId) {
            $query->where($this->soldItemFilter('poss', $productId));
        }
        $top_5_products = $query
        ->groupBy('poss.product_id')
        ->orderBy(DB::raw('SUM(poss.qty)'), 'DESC')
        ->limit(5)
        ->get();
        // End of top 5 selling products

        // Recent 5 Sales
        $sold_qty  = "(SELECT COUNT(sales_id) FROM p_o_s_soldstocks pos_ss where pos_ss.sales_id = pos_s.id) as total_item";

        $query = DB::table('p_o_s_sales as pos_s')
        ->join('p_o_s_soldstocks as pos_ss', 'pos_s.id','=','pos_ss.sales_id')
        ->rightjoin('customers as cust', 'pos_s.customer_id','=','cust.id')
        ->select(DB::raw("pos_s.*, cust.*, cust.id as cust_id, pos_s.id as id, pos_ss.sales_id as poss_sales_id, $sold_qty"));
        if ($productId) {
            $query->where($this->soldItemFilter('pos_ss', $productId));
        }
        $recent_5_sales = $query
        ->groupBy('pos_ss.sales_id')
        ->orderBy('pos_s.id', 'DESC')
        ->limit(5)
        ->get();
        // End of Recent 5 Sales

        // Top 5 Customers
        $sales_count  = "(SELECT COUNT(customer_id) FROM p_o_s_sales pos_s where pos_s.customer_id = cust.id) as total_sales_count";
        $total_sales  = "(SELECT SUM(amount_due) FROM p_o_s_sales pos_s where pos_s.customer_id = cust.id) as total_amount";

        $query = DB::table('p_o_s_sales as pos_s')
        ->join('customers as cust', 'pos_s.customer_id','=','cust.id')
        ->select(DB::raw("pos_s.*, cust.*, cust.id as cust_id, pos_s.id as id, $sales_count, $total_sales"));
        if ($productId) {
            $query->join('p_o_s_soldstocks as poss', 'pos_s.id', '=', 'poss.sales_id')
                ->where($this->soldItemFilter('poss', $productId));
        }
        $top_5_customers = $query
        ->groupBy('pos_s.customer_id')
        ->orderBy('pos_s.customer_id', 'DESC')
        ->limit(5)
        ->get();
        // End of Top 5 Customers

        // for popup notification query about to out of stock products
        // Plain-product usage only: size-variant sales and orders draw from the variant's stock.
        $total_soldstock  = Product::plainSoldQtySql('prod') . " as total_soldstock";
        $total_stock  = "(SELECT SUM(added_qty) FROM inventories inv where inv.pro_id = prod.id) as total_stock";

        $popup_data = DB::table('products as prod')
        ->leftjoin('p_o_s_soldstocks as poss', 'poss.product_id','=','prod.id')
        ->select(DB::raw("poss.*, prod.*, prod.id as prod_id, poss.id as id, $total_soldstock, $total_stock"))
        ->where('inventory_status', 'Active')
        ->groupBy('prod.id')
        ->orderBy(DB::raw('prod.name'), 'ASC')
        ->get();
        // End for popup notification

        return view('point-of-sale.index', compact(
            'total_non_tax_sales_today',
            'amount_expenses_today',
            'over_all_no_OR_expenses',
            'over_all_sales',
            'ca_expenses',
            'customer_unpaid',
            'cash_advance',
            'startDate',
            'endDate',
            'trans_count_today',
            'trans_today',
            'trans_count_yesterday',
            'trans_yesterday',
            'trans_count_week',
            'trans_week',
            'trans_count_curr_month',
            'trans_curr_month',
            'trans_count_curr_year',
            'trans_curr_year',
            'top_5_products',
            'recent_5_sales',
            'top_5_customers',
            'popup_data',
            'products',
            'productId'
        ));
    }


    // This codes going to bottom are used for public POS entry
    function publicFindCustomerOnly(Request $request)
    {

        $s = $request->cust_name;

        if(!$s) return [];

        $customer = Customer::select('*',DB::raw('CONCAT(`first_name`," ",`middle_name`," ",`last_name`) as full_name'))
            ->where('individual', '=', 1)
            ->where(DB::raw('TRIM(CONCAT(first_name, " ", middle_name, " ", last_name))'), 'LIKE', "%$s%")
            ->first();

        if(!$customer) {

        $customer = Customer::select('*', DB::raw('company_name as full_name'))
            ->where('individual', '=', 0)
            ->where('company_name', 'LIKE', "%$s%")
            ->first();
        }
        return $customer? $customer: [];
    }

    function publicFindProductAutoSuggest(Request $request){

        return $this->findProductAutoSuggest($request);

        $s = $request->term;
        $product = Product::select('id', 'name', 'sr_priority')
            ->where('name', 'LIKE', "%$s%")
            ->orderBy('name')
            ->orderBy('sr_priority','ASC');
        $products = $product->get();
        $response = [];
        foreach($products as $c){
            if(empty($c->sr_priority)){
                $response[] = [ 'id' => $c->id, 'label' => $c->name, 'value' => $c->name ];
            }else{
                $response[] = [ 'id' => $c->id, 'label' => $c->name.' -> '.$c->sr_priority, 'value' => $c->name ];
            }
        }
        return $response;
    }

    function publicFindProduct(Request $request){

        return $this->findProduct($request);

        $s = $request->s;

        $total_added_qty = "(SELECT SUM(added_qty) FROM inventories inv where prod.id = inv.pro_id) as total_added_qty";
        $sold_qty  = "(SELECT COALESCE(SUM(qty), 0) FROM p_o_s_soldstocks pos_s where prod.id = pos_s.product_id) + (SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_deductions od where od.product_id = prod.id) + (SELECT COALESCE(SUM(quantity), 0) FROM inventory_order_reservations res where res.product_id = prod.id) as sold_qty";
    
        if(!empty($request->prod_id)) {

            $searchproduct  = Product::from('products as prod')
            ->select(DB::raw("prod.*, prod.id as pro_id, $sold_qty, $total_added_qty"))
            ->where('prod.id', $request->prod_id)
            ->first();

            // $searchproduct = Product::find($request->prod_id);
            if($searchproduct) {
                $searchproduct->name = trim("{$searchproduct->name}");
                $searchproduct->available_stock = $this->posProductAvailableStock($searchproduct->id);
            }

            return $searchproduct? $searchproduct: [];
        }

        if(!$s) return [];

        // $searchproduct = Product::where('name', 'LIKE', "$s%")
        $searchproduct  = Product::from('products as prod')
        ->select(DB::raw("prod.*, prod.id as pro_id, $sold_qty, $total_added_qty"))
        ->where('prod.name', 'LIKE', "$s%")
        ->orWhere('prod.barcode', $s)
        ->first();

        return $searchproduct? $searchproduct: [];
    }

    public function publicGetCustomersAutoSuggest(Request $request)
    {
        $s = $request->term;
        $customer = Customer::select('*', DB::raw('TRIM(CONCAT(first_name, " ", middle_name, " ", last_name)) as `name`'))

            ->where('individual', '=', 1)
            ->where(function($query) use ($s){

                $query->where('first_name', 'LIKE', "$s%")
                    ->orWhere('middle_name', 'LIKE', "$s%")
                    ->orWhere('last_name', 'LIKE', "$s%");
            });
        $customer = Customer::select('*', 'company_name as name')

            ->where('individual', '=', 0)
            ->where('company_name', 'LIKE', "$s%")
            ->unionAll($customer);

        $customers = $customer->get();

        $response = [];
        foreach($customers as $c){

            $response[] = [ 'id' => $c->id, 'label' => $c->name, 'value' => $c->name ];
        }

        return $response;
    }

    public function savePOSentry(Request $request){
        
        // dd($request->all());
        $username = Cookie::get('Username');

        $confirm_username = DtrPassword::where('username', $username)
        ->first();

        $emp_id = $confirm_username->e_id;
        $comp_name = gethostname();

        if(empty($request->products)){
            return back()->with('warning','No sales to be save!');
        }

        if(empty($request->customer_id)){

            $customer = Customer::where('last_name', 'Cash')
            ->orWhere('middle_name', 'Cash')
            ->orWhere('first_name', 'Cash')
            ->orWhere('company_name', 'Cash')
            ->first();
            
                if(empty($customer)){
                    $customer = new Customer();
                    $customer->last_name = 'Cash';
                    $customer->individual = '1';
                    $customer->save();

                    $customer_id = $customer->id;
                }
            $customer_id = $customer->id;
        }else{
            $customer_id = $request->customer_id;
        }

        try {
            DB::transaction(function () use ($request, $customer_id, $emp_id, $comp_name) {
                $this->assertAvailableStock($request->products);
                $pos_sales = new POS_sales();
                $pos_sales->customer_id = $customer_id;
                $pos_sales->amount_due = $request->amount_due;
                $pos_sales->amt_balance = $request->amt_balance;
                $pos_sales->sales_date = $request->date;
                $pos_sales->status = $request->status;
                $pos_sales->emp_id = $emp_id;
                $pos_sales->comp_name = $comp_name;
                $pos_sales->save();
                foreach ($request->products as $product) {
                    $product['sales_id'] = $pos_sales->id;
                    $product['date'] = $request->date;
                    if (empty($product['variant_id'])) unset($product['variant_id']);
                    if (empty($product['batch_id'])) unset($product['batch_id']);
                    POS_soldstock::create($product);
                }
            });
        } catch (\RuntimeException $error) {
            return back()->with('warning', $error->getMessage());
        }
    
        return back()->with('success','Sales entry is successfully saved.');
    }

    public function posEntryAccess(){

        $value = Cookie::get('Username');

        if(!empty($value)){
            return redirect('point-of-sale/pos-entry/sales-entry');
        }else{
            return view('point-of-sale/pos-entry/access');
        }
    }

    public function publicPOSentry(){

        $value = Cookie::get('Username');

        if(!empty($value)){
            return view('point-of-sale/pos-entry/sales-entry');
        }else{
            return redirect('point-of-sale/pos-entry/access');
        }
    }

    public function posEntryAccessVerified(Request $request){

        $qrcode = $request->token;
        $username = $request->username;
        $password = $request->password;

        if(!empty($qrcode)){

            $confirm_access = DtrPassword::where('token', $qrcode)->first();

            if(empty($confirm_access)){
                return back()->with('warning', 'Sorry!!! QR code not found... Please try again...');
            }
        }else{

            $confirm_access = DtrPassword::where('username', $username)
            ->where('password', $password)
            ->first();
    
            if(empty($confirm_access)){
                return back()->with('warning', 'Sorry!!! Username or password not found... Please try again...');
            }
        }
            
        $name = 'Username';
        $value = $confirm_access->username;
        $minutes = 1440;

        Cookie::queue($name, $value, $minutes);
        // Cookie::queue(Cookie::forget('Username'));
        // $value = Cookie::get('Username');
        return redirect('point-of-sale/pos-entry/sales-entry');
    }

    public function salesReports(Request $request){

        $date_from = 0;
        $date_to = 0;

        $total_amount  = "(SELECT SUM(amount) FROM p_o_s_soldstocks soldstocks where soldstocks.product_id = products.id) as total_amount";
        $total_solds  = "(SELECT SUM(qty) FROM p_o_s_soldstocks soldstocks where soldstocks.product_id = products.id) as total_solds";

        $salesReports = DB::table('products')
        ->leftjoin('p_o_s_soldstocks as soldstocks', 'soldstocks.product_id', '=', 'products.id')
        ->leftjoin('p_o_s_sales as sales', 'sales.id', '=', 'soldstocks.sales_id')
        ->select(DB::raw("products.*, soldstocks.*, sales.*, products.id as prod_id, $total_amount, $total_solds"))
        ->groupBy('products.id')
        ->orderBy('products.name', 'ASC')
        ->get();

        // dd($salesReports);
        return view('point-of-sale.sales-reports', compact('salesReports','date_from','date_to'));
    }

    public function searchReports(Request $request){

        $search = $request->search;
        $date_from = $request->date_from;
        $date_to = $request->date_to;

        if(empty($date_from) && empty($date_to)){
            $date_from = 0;
            $date_to = 0;
        }

        if(!empty($search) && !empty($date_from)){

            $total_amount  = "(SELECT SUM(amount) FROM p_o_s_soldstocks soldstocks where soldstocks.product_id = products.id AND soldstocks.date BETWEEN '$date_from' AND '$date_to') as total_amount";
            $total_solds  = "(SELECT SUM(qty) FROM p_o_s_soldstocks soldstocks where soldstocks.product_id = products.id AND soldstocks.date BETWEEN '$date_from' AND '$date_to') as total_solds";
    
            $salesReports = DB::table('products')
            ->leftjoin('p_o_s_soldstocks as soldstocks', 'soldstocks.product_id', '=', 'products.id')
            ->leftjoin('p_o_s_sales as sales', 'sales.id', '=', 'soldstocks.sales_id')
            ->select(DB::raw("products.*, soldstocks.*, sales.*, products.id as prod_id, $total_amount, $total_solds"))
            ->whereDate('soldstocks.date', '>=', $date_from)
            ->whereDate('soldstocks.date', '<=', $date_to)
            ->where('products.name', 'LIKE', "%$search%")
            ->groupBy('products.id')
            ->orderBy('products.name', 'ASC')
            ->get();

            return view('point-of-sale.sales-reports', compact('salesReports','date_from','date_to'));

        }elseif(empty($search) && !empty($date_from)){

            $total_amount  = "(SELECT SUM(amount) FROM p_o_s_soldstocks soldstocks where soldstocks.product_id = products.id AND soldstocks.date BETWEEN '$date_from' AND '$date_to') as total_amount";
            $total_solds  = "(SELECT SUM(qty) FROM p_o_s_soldstocks soldstocks where soldstocks.product_id = products.id AND soldstocks.date BETWEEN '$date_from' AND '$date_to') as total_solds";
    
            $salesReports = DB::table('products')
            ->leftjoin('p_o_s_soldstocks as soldstocks', 'soldstocks.product_id', '=', 'products.id')
            ->leftjoin('p_o_s_sales as sales', 'sales.id', '=', 'soldstocks.sales_id')
            ->select(DB::raw("products.*, soldstocks.*, sales.*, products.id as prod_id, $total_amount, $total_solds"))
            ->whereDate('soldstocks.date', '>=', $date_from)
            ->whereDate('soldstocks.date', '<=', $date_to)
            ->groupBy('products.id')
            ->orderBy('products.name', 'ASC')
            ->get();

            return view('point-of-sale.sales-reports', compact('salesReports','date_from','date_to'));

        }else{

            $total_amount  = "(SELECT SUM(amount) FROM p_o_s_soldstocks soldstocks where soldstocks.product_id = products.id) as total_amount";
            $total_solds  = "(SELECT SUM(qty) FROM p_o_s_soldstocks soldstocks where soldstocks.product_id = products.id) as total_solds";
    
            $salesReports = DB::table('products')
            ->leftjoin('p_o_s_soldstocks as soldstocks', 'soldstocks.product_id', '=', 'products.id')
            ->leftjoin('p_o_s_sales as sales', 'sales.id', '=', 'soldstocks.sales_id')
            ->select(DB::raw("products.*, soldstocks.*, sales.*, products.id as prod_id, $total_amount, $total_solds"))
            ->where('products.name', 'LIKE', "%$search%")
            ->groupBy('products.id')
            ->orderBy('products.name', 'ASC')
            ->get();

            return view('point-of-sale.sales-reports', compact('salesReports','date_from','date_to'));
        }
    }

    public function productSalesDetails($id, $datefrom, $dateto){
        
        $product = Product::where('id', $id)->first();

        if(empty($datefrom) && empty($dateto)){

            $product_detail_sales = POS_soldstock::where('product_id', $id)
            ->get();
    
            return view('point-of-sale.product-detail-sales', compact('product_detail_sales','product')); 

        }else{

            $product_detail_sales = POS_soldstock::where('product_id', $id)
            ->whereDate('date', '>=', $datefrom)
            ->whereDate('date', '<=', $dateto)
            ->get();
    
            return view('point-of-sale.product-detail-sales', compact('product_detail_sales','product'));
        }
    }

    public function bulkPay(Request $request){

        if(empty($request->pay)){
            return redirect('point-of-sale/reports')
            ->with('warning', 'Please select transaction first to perform bulk pay!!!');
        }

        foreach($request->pay as $pay) {

            $paid = POS_sales::find($pay)->update([
                'amt_balance' => null,
                'status' => 'Paid']
            ); 
        }
        return redirect('point-of-sale/reports')
            ->with('success', 'Paying balance is done.');
    }

    private function assertAvailableStock($rows, $excludedSalesId = null)
    {
        $required = [];
        $requiredVariants = [];
        $requiredBatches = [];
        foreach ($rows as $row) {
            $productId = isset($row['product_id']) ? (int) $row['product_id'] : 0;
            $quantity = isset($row['qty']) ? (float) $row['qty'] : 0;
            if ($productId < 1 || $quantity <= 0) {
                throw new \RuntimeException('A POS item has an invalid product or quantity.');
            }
            if (!empty($row['variant_id'])) {
                if (!Schema::hasTable('product_variants') || !Schema::hasColumn('p_o_s_soldstocks', 'variant_id')) {
                    throw new \RuntimeException('Apply the latest POS variant stock migration before selling size variants.');
                }
                $variantId = (int) $row['variant_id'];
                if (!isset($requiredVariants[$variantId])) {
                    $requiredVariants[$variantId] = ['product_id' => $productId, 'quantity' => 0];
                }
                if ($requiredVariants[$variantId]['product_id'] !== $productId) {
                    throw new \RuntimeException('A selected size does not belong to the selected product.');
                }
                $requiredVariants[$variantId]['quantity'] += $quantity;
            } else {
                $required[$productId] = isset($required[$productId])
                    ? $required[$productId] + $quantity : $quantity;
                if (!empty($row['batch_id'])) {
                    if (!\App\ProductBatch::posBatchLinkReady()) {
                        throw new \RuntimeException('Apply the latest POS batch migration before selling by batch.');
                    }
                    $batchId = (int) $row['batch_id'];
                    if (!isset($requiredBatches[$batchId])) {
                        $requiredBatches[$batchId] = ['product_id' => $productId, 'quantity' => 0];
                    }
                    if ($requiredBatches[$batchId]['product_id'] !== $productId) {
                        throw new \RuntimeException('A selected batch does not belong to the selected product.');
                    }
                    $requiredBatches[$batchId]['quantity'] += $quantity;
                }
            }
        }
        $productIds = array_keys($required);
        sort($productIds);
        foreach ($productIds as $productId) {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            if (!$product) {
                throw new \RuntimeException('A POS product no longer exists. Refresh the sale and try again.');
            }
            if ($product->inventory_status !== 'Active') {
                // Not tracked in inventory (services, fees, seminars): no stock to check.
                continue;
            }
            $available = Product::plainAvailableStock($productId, $excludedSalesId);
            if ($available + 0.00001 < $required[$productId]) {
                throw new \RuntimeException('Not enough available stock for ' . $product->name . '. Available: ' . max(0, $available) . ', requested: ' . $required[$productId] . '.');
            }
        }

        // Batches picked at the POS: each must belong to its product, not be expired,
        // and have enough left. When editing a sale, a batch it already sold from may
        // have expired since, so that one is allowed through.
        $alreadyOnSale = [];
        if ($excludedSalesId !== null && !empty($requiredBatches)) {
            foreach (DB::table('p_o_s_soldstocks')->where('sales_id', $excludedSalesId)
                ->whereNotNull('batch_id')->pluck('batch_id') as $existingBatchId) {
                $alreadyOnSale[(int) $existingBatchId] = true;
            }
        }
        foreach ($requiredBatches as $batchId => $requiredBatch) {
            $batch = null;
            foreach (\App\ProductBatch::stockFor($requiredBatch['product_id'], $excludedSalesId)['batches'] as $candidate) {
                if ((int) $candidate['id'] === $batchId) $batch = $candidate;
            }
            if (!$batch) {
                throw new \RuntimeException('A selected batch no longer exists. Refresh the sale and try again.');
            }
            if ($batch['status'] === 'Expired' && !isset($alreadyOnSale[$batchId])) {
                throw new \RuntimeException('Batch ' . $batch['batch_code'] . ' has expired and cannot be sold.');
            }
            if ($batch['qty'] + 0.00001 < $requiredBatch['quantity']) {
                throw new \RuntimeException('Not enough stock in batch ' . $batch['batch_code'] . '. Available: ' . max(0, $batch['qty']) . ', requested: ' . $requiredBatch['quantity'] . '.');
            }
        }

        foreach ($requiredVariants as $variantId => $requiredVariant) {
            $variant = DB::table('product_variants')->where('id', $variantId)
                ->where('product_id', $requiredVariant['product_id'])->lockForUpdate()->first();
            if (!$variant) {
                throw new \RuntimeException('A selected product size no longer exists. Refresh the sale and try again.');
            }
            $available = $this->posVariantAvailableStock($variantId, $variant->stock_qty, $excludedSalesId);
            if ($available + 0.00001 < $requiredVariant['quantity']) {
                throw new \RuntimeException('Not enough available stock for ' . $variant->variant_name . '. Available: ' . max(0, $available) . ', requested: ' . $requiredVariant['quantity'] . '.');
            }
        }
    }
}
