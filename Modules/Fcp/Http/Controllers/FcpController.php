<?php
namespace Modules\Fcp\Http\Controllers;
use App\Http\Controllers\Controller;
use App\Services\ConsignmentCustomerMatcher;
use App\Services\ImportCustomerSelection;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\{Rule, ValidationException};
use Modules\Billing\Services\SalesAccess;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Services\BranchAccessService;
use Modules\Fcp\Services\FcpCustomerRequests;
use Modules\Fcp\Services\FcpDepositProof;
use Modules\Fcp\Services\FcpFunding;
use Modules\Fcp\Services\FcpLedger;
use Modules\Fcp\Services\FcpOnlinePayments;
use Modules\Fcp\Services\FcpReceiptImage;
use PhpOffice\PhpSpreadsheet\{Spreadsheet, Writer\Xlsx, Cell\DataType};
class FcpController extends Controller
{
    public function __construct(private FcpLedger $ledger) {}
    private function authorizeAction(Request $r, string $action = 'view'): void
    {
        abort_unless($this->ledger->allowed($r->user()) && $this->ledger->allowed($r->user(),$action),403);
    }
    private function branches($user) { return Branch::whereIn('id', app(BranchAccessService::class)->branchIdsFor($user))->orderBy('name')->get(); }
    private function filtered(Request $r)
    {
        $r->validate(['q'=>'nullable|string|max:100','route'=>['nullable',Rule::in(['Dubai','China'])],'status'=>['nullable',Rule::in(['pending','paid'])],'from'=>'nullable|date_format:Y-m-d','until'=>'nullable|date_format:Y-m-d|after_or_equal:from','currency'=>'nullable|string|size:3']);
        $q = $this->ledger->query($r->user());
        foreach (['route','status','currency'] as $field) if ($r->filled($field)) $q->where($field,$r->$field);
        if ($r->filled('from')) $q->where('created_at','>=',$r->from.' 00:00:00');
        if ($r->filled('until')) $q->where('created_at','<',\Carbon\Carbon::parse($r->until)->addDay()->startOfDay());
        if ($r->filled('q')) {
            $term='%'.addcslashes(trim($r->q),'%_\\').'%';
            $q->where(fn($q)=>$q->where('client_name','like',$term)->orWhere('supplier_name','like',$term)->orWhere('invoice_reference','like',$term)->orWhere('payment_reference','like',$term)->orWhere('transaction_number','like',strtoupper($term))->orWhere('id',(int)preg_replace('/^FCP-/i','',trim($r->q))));
        }
        return $q;
    }
    public function index(Request $r)
    {
        $this->authorizeAction($r);
        $query=$this->filtered($r);
        $summary=(clone $query)->select('currency')->selectRaw('COUNT(*) as count, SUM(amount) as amount, SUM(handling_fee) as fee, SUM(total_funds) as total')->groupBy('currency')->get();
        $records=$this->ledger->withSupplierReceiptCount($query)->orderByDesc('id')->paginate(25)->withQueryString();
        $currencies = $this->ledger->query($r->user())->distinct()->orderBy('currency')->pluck('currency');
        return view('fcp::index', [
            'records' => $records, 'summary' => $summary, 'currencies' => $currencies,
            'settings' => DB::table('fcp_settings')->find(1), 'ledger' => $this->ledger,
            'exchangeCurrencies' => $this->ledger->exchangeCurrencies(),
        ]);
    }
    private function customerRequestQuery(Request $request, FcpCustomerRequests $requests)
    {
        return $requests->forStaff($request->user())
            ->join('clients', 'clients.id', '=', 'fcp_customer_requests.client_id')
            ->leftJoin('users', 'users.id', '=', 'clients.user_id')
            ->select('fcp_customer_requests.*', 'clients.name as client_name')
            ->selectRaw("COALESCE(NULLIF(users.email, ''), clients.email) as client_email");
    }

    public function customerRequests(Request $request, FcpCustomerRequests $requests)
    {
        $this->authorizeAction($request);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'route' => ['nullable', Rule::in(['China', 'Dubai'])],
            'method' => ['nullable', Rule::in(array_keys(FcpCustomerRequests::PAYMENT_METHODS))],
            'receipt' => ['nullable', Rule::in(['attached', 'missing'])],
        ]);

        $query = $this->customerRequestQuery($request, $requests)->whereNull('fcp_customer_requests.funded_transaction_id');
        if ($request->filled('route')) {
            $query->where('fcp_customer_requests.route', $filters['route']);
        }
        if ($request->filled('method')) {
            $query->where('fcp_customer_requests.payment_method', $filters['method']);
        }
        if ($request->filled('receipt')) {
            $method = $filters['receipt'] === 'attached' ? 'whereNotNull' : 'whereNull';
            $query->{$method}('fcp_customer_requests.deposit_proof_path');
        }
        if ($request->filled('q')) {
            $text = trim($filters['q']);
            $term = '%'.addcslashes($text, '%_\\').'%';
            $query->where(function ($query) use ($term, $text) {
                $query->where('clients.name', 'like', $term)
                    ->orWhere('clients.email', 'like', $term)
                    ->orWhere('users.email', 'like', $term)
                    ->orWhere('fcp_customer_requests.supplier_name', 'like', $term)
                    ->orWhere('fcp_customer_requests.invoice_reference', 'like', $term);

                if (preg_match('/^(?:FCP-R-)?([1-9][0-9]{0,19})$/i', $text, $match)) {
                    $query->orWhere('fcp_customer_requests.id', $match[1]);
                }
            });
        }

        $records = $query->orderByDesc('fcp_customer_requests.id')->paginate(25)->withQueryString();
        return view('fcp::customer-requests', ['records' => $records, 'methods' => FcpCustomerRequests::PAYMENT_METHODS]);
    }

    public function showCustomerRequest(Request $request, int $id, FcpCustomerRequests $requests, FcpFunding $funding, FcpOnlinePayments $online)
    {
        $this->authorizeAction($request);
        $record = $this->customerRequestQuery($request, $requests)->where('fcp_customer_requests.id', $id)->first();
        abort_unless($record, 404);

        $manual = in_array($record->payment_method, FcpDepositProof::METHODS, true);
        $isOnline = isset(FcpOnlinePayments::METHODS[$record->payment_method]);
        $attempt = $isOnline ? $online->latest($id) : null;
        $quote = $record->funded_transaction_id ? null : $online->quote($record, $attempt);
        return view('fcp::customer-request', [
            'record' => $record, 'methods' => FcpCustomerRequests::PAYMENT_METHODS, 'manual' => $manual,
            'isOnline' => $isOnline, 'canPayOnline' => (bool) $online->methods($record, $quote),
            'attempt' => $attempt, 'quote' => $funding->display($record, $quote),
            'canPromptPayment' => $record->payment_method === 'mobile_money' && !$record->funded_transaction_id
                && $attempt?->status !== 'review' && $this->ledger->allowed($request->user(), 'confirm-paid')
                && (in_array($attempt?->status, FcpOnlinePayments::PENDING, true) || $online->methods($record, $quote)),
            'canApproveDeposit' => $manual && $record->deposit_proof_path && $quote && $this->ledger->allowed($request->user(), 'confirm-paid'),
        ]);
    }

    public function startMobileMoneyPrompt(Request $request, int $id, FcpCustomerRequests $requests, FcpFunding $funding, FcpOnlinePayments $online)
    {
        $record = $this->mobileMoneyRequest($request, $id, $requests);
        $input = $request->validate([
            'phone' => ['required', 'string', 'regex:/^0[79][0-9]{8}$/D'],
            'network' => ['required', 'in:mtn,airtel,zamtel'],
            'idempotencyKey' => ['required', 'uuid'],
            'quoteToken' => ['required', 'alpha_num', 'size:64'],
        ], ['phone.regex' => 'Enter a 10-digit mobile number starting with 07 or 09.']);
        $input['phone'] = '260'.substr($input['phone'], 1);
        $attempt = $online->start($record, $input + ['method' => 'mobile-money'], (int) $request->user()->id);

        return $this->mobileMoneyResponse($this->mobileMoneyRequest($request, $id, $requests), $attempt, $funding, $online);
    }

    public function mobileMoneyStatus(Request $request, int $id, FcpCustomerRequests $requests, FcpFunding $funding, FcpOnlinePayments $online)
    {
        $record = $this->mobileMoneyRequest($request, $id, $requests);
        $attempt = $online->latest($id);
        if (in_array($attempt?->status, FcpOnlinePayments::PENDING, true)) {
            try {
                $attempt = $online->refresh($attempt);
                $record = $this->mobileMoneyRequest($request, $id, $requests);
            } catch (\RuntimeException $exception) {
                report($exception);
            }
        }

        return $this->mobileMoneyResponse($record, $attempt, $funding, $online);
    }

    private function mobileMoneyRequest(Request $request, int $id, FcpCustomerRequests $requests): object
    {
        $this->authorizeAction($request, 'confirm-paid');
        $record = $requests->forStaff($request->user())->where('id', $id)->first();
        abort_unless($record?->payment_method === 'mobile_money', 404);

        return $record;
    }

    private function mobileMoneyResponse(object $record, ?object $attempt, FcpFunding $funding, FcpOnlinePayments $online)
    {
        $quote = $online->quote($record, $attempt);

        return response()->json([
            'status' => $record->funded_transaction_id ? 'succeeded' : $attempt?->status,
            'quote' => $funding->display($record, $quote),
            'canStart' => in_array($attempt?->status, [null, 'failed'], true) && in_array('mobile-money', $online->methods($record, $quote), true),
            'transactionUrl' => $record->funded_transaction_id ? route('fcp.show', $record->funded_transaction_id, false) : null,
        ])->header('Cache-Control', 'no-store');
    }

    public function approveDeposit(Request $request, int $id, FcpCustomerRequests $requests, FcpFunding $funding)
    {
        $this->authorizeAction($request, 'confirm-paid');
        $input = $request->validate([
            'confirmed' => 'accepted', 'quote_token' => 'required|alpha_num|size:64', 'deposit_reference' => 'required|string|max:160',
        ]);
        $transaction = DB::transaction(function () use ($request, $id, $requests, $funding, $input) {
            $record = $requests->forStaff($request->user())->where('id', $id)->lockForUpdate()->first();
            abort_unless($record, 404);
            if (!in_array($record->payment_method, FcpDepositProof::METHODS, true) || !$record->deposit_proof_path
                || !Storage::disk('local')->exists($record->deposit_proof_path)) {
                throw ValidationException::withMessages(['confirmed' => 'A valid deposit receipt is required before approval.']);
            }
            if ($record->funded_transaction_id) return (int) $record->funded_transaction_id;
            if (!$record->deposit_proof_hash || DB::table('fcp_transactions')->where('funding_proof_hash', $record->deposit_proof_hash)->exists()) {
                throw ValidationException::withMessages(['confirmed' => 'This receipt has already been used or needs review.']);
            }
            $quote = $funding->quote($record);
            if (!$quote || !hash_equals($funding->token($record, $quote), $input['quote_token'])) {
                throw ValidationException::withMessages(['confirmed' => 'The quoted total changed. Review the current amount before approving.']);
            }
            try {
                return $funding->record($record, $quote, $request->user()->id, $input['deposit_reference']);
            } catch (QueryException $exception) {
                if (str_contains($exception->getMessage(), 'funding_proof_hash')) {
                    throw ValidationException::withMessages(['confirmed' => 'This receipt has already been used for another transfer.']);
                }
                throw $exception;
            }
        }, 3);
        return redirect()->route('fcp.show', $transaction)->with('success', 'Customer deposit confirmed. The transfer is ready for supplier payment.');
    }

    public function downloadDepositProof(Request $request, int $id, FcpCustomerRequests $requests)
    {
        $this->authorizeAction($request);
        $record = $requests->forStaff($request->user())->where('id', $id)->first();
        abort_unless($record, 404);

        return \Modules\Fcp\Services\FcpDepositProof::download($record);
    }

    public function create(Request $r)
    {
        $this->authorizeAction($r,'create');
        $settings = DB::table('fcp_settings')->find(1);
        return view('fcp::create',['canOverrideFee'=>$this->ledger->canOverrideFee($r->user()),'branches'=>$this->branches($r->user()),'currencies'=>DB::table('currencies')->where('status',1)->orderBy('code')->pluck('code'),'settings'=>$settings,'requestKey'=>Str::uuid(),'fx'=>$this->ledger->rates($settings),'baseRates'=>$this->ledger->baseRates($settings),'branchCurrencies'=>$this->branches($r->user())->mapWithKeys(fn($branch)=>[$branch->id=>app(BranchAccessService::class)->currencyFor(null,$branch,true)])->all()]);
    }

    public function contacts(Request $request, SalesAccess $access)
    {
        $this->authorizeAction($request, 'create');
        $data = $request->validate([
            'branch_id' => 'required|integer', 'type' => 'required|in:client,supplier', 'q' => 'required|string|min:2|max:160',
        ]);
        $branchId = (int) $data['branch_id'];
        abort_unless($this->branches($request->user())->contains('id', $branchId), 403);

        $words = preg_split('/\s+/u', $data['q'], -1, PREG_SPLIT_NO_EMPTY);
        if ($data['type'] === 'supplier') {
            $query = FcpLedger::activeTransactions();
            foreach ($words as $word) {
                $query->whereRaw('LOWER(supplier_name) LIKE ?', ['%' . addcslashes(mb_strtolower($word), '\\%_') . '%']);
            }
            return response()->json($query->selectRaw('MIN(supplier_name) as name, supplier_phone as phone, supplier_email as email')
                ->groupByRaw('LOWER(supplier_name), supplier_phone, supplier_email')
                ->orderBy('name')->orderByRaw('supplier_phone IS NULL')->orderBy('phone')->orderBy('email')->limit(12)->get());
        }

        $query = $access->customers($request->user(), $branchId);
        $query->where(function ($matches) use ($words, $data) {
            $matches->where(function ($text) use ($words) {
                foreach ($words as $word) {
                    $term = '%' . addcslashes(mb_strtolower($word), '\\%_') . '%';
                    $text->where(function ($fields) use ($term) {
                        $fields->whereRaw('LOWER(name) LIKE ?', [$term])->orWhereRaw('LOWER(email) LIKE ?', [$term])
                            ->orWhere('responsible_mobile', 'like', $term)->orWhere('secondary_mobile', 'like', $term);
                    });
                }
            });
            if ($phone = ConsignmentCustomerMatcher::phone($data['q'])) {
                $forms = [$phone, '+' . $phone];
                if (preg_match('/^(260|263)(\d{9})$/', $phone, $parts)) {
                    $forms[] = '0' . $parts[2];
                }
                $matches->orWhereIn('responsible_mobile', $forms)->orWhereIn('secondary_mobile', $forms);
            }
        });
        return response()->json($query->orderBy('name')->orderBy('id')->limit(12)->get(['id', 'name', 'email', 'responsible_mobile']));
    }

    public function createCustomer(Request $request, ImportCustomerSelection $customers)
    {
        $this->authorizeAction($request, 'create');
        $user = $request->user();
        abort_unless(app(BranchAccessService::class)->isTopAdmin($user) || $user->can('create-customers'), 403);
        $data = $request->validate([
            'branch_id' => 'required|integer', 'first_name' => 'required|string|max:80', 'last_name' => 'required|string|max:79',
            'email' => 'required|email|max:191', 'phone' => 'required|string|max:40',
        ]);
        $branchId = (int) $data['branch_id'];
        abort_unless($this->branches($user)->contains('id', $branchId), 403);
        $client = $customers->createStaffCustomer($data, $branchId, $user, 'fcp_customer_created', 'Customer created from a supplier payment.');

        return response()->json($client->only(['id', 'name']), 201);
    }

    public function store(Request $r)
    {
        $this->authorizeAction($r,'create');
        if ($r->filled('fee_percent') || $r->filled('fee_reason')) {
            abort_unless($this->ledger->canOverrideFee($r->user()), 403);
        }
        $fee = $r->validate([
            'fee_percent' => ['nullable', 'required_with:fee_reason', 'numeric', 'between:0,100', 'regex:/^\d{1,3}(\.\d{1,2})?$/D'],
            'fee_reason' => ['nullable', 'required_with:fee_percent', 'string', 'min:5', 'max:500'],
        ]);
        $overrideBps = isset($fee['fee_percent']) ? (int) bcmul((string) $fee['fee_percent'], '100', 0) : null;
        $feeReason = $fee['fee_reason'] ?? null;
        $data=$r->validate(['request_key'=>'required|uuid','branch_id'=>['required','integer',Rule::in($this->branches($r->user())->pluck('id')->all())],'client_name'=>'required|string|max:160','supplier_name'=>'required|string|max:160','route'=>['required',Rule::in(['Dubai','China'])],'currency'=>['required',Rule::exists('currencies','code')->where('status',1)],'supplier_currency'=>['required',Rule::exists('currencies','code')->where('status',1)],'expected_rate'=>['required','numeric','gt:0','regex:/^\d{1,12}(\.\d{1,12})?$/D'],'invoice_reference'=>'nullable|string|max:100','notes'=>'nullable|string|max:2000','settings_version'=>'required|integer']);
        $data += $r->validate([
            'amount_basis' => ['sometimes', Rule::in(['send', 'receive'])],
            'amount' => ['exclude_if:amount_basis,receive', 'required', 'regex:/^\d{1,10}(\.\d{1,2})?$/D'],
            'receiving_amount' => ['exclude_unless:amount_basis,receive', 'required', 'numeric', 'gt:0', 'regex:/^\d{1,10}(\.\d{1,2})?$/D'],
            'client_id' => 'nullable|integer|min:1',
            'supplier_phone' => ['bail', 'required', 'string', 'max:32', function ($attribute, $value, $fail) {
                if (!preg_match('/^\+[1-9][0-9]{7,14}$/D', preg_replace('/[ ()-]/', '', $value))) {
                    $fail('Enter a valid supplier phone number with its country code.');
                }
            }],
            'supplier_email' => ['nullable', 'email', 'max:254'],
        ]);
        $data['supplier_phone'] = preg_replace('/[ ()-]/', '', $data['supplier_phone']);
        $data['supplier_email'] = $data['supplier_email'] ?? null;
        $basis = $data['amount_basis'] ?? 'send';
        $inputField = $basis === 'receive' ? 'receiving_amount' : 'amount';
        $id=DB::transaction(function() use($r,$data,$basis,$inputField,$overrideBps,$feeReason) {
            $settings=DB::table('fcp_settings')->where('id',1)->lockForUpdate()->first();
            $existing=DB::table('fcp_transactions')->where('request_key',$data['request_key'])->first();
            if ($existing) {
                abort_unless($this->ledger->query($r->user())->where('id',$existing->id)->exists() && (int)$existing->created_by===(int)$r->user()->id,403);
                foreach (['branch_id','client_id','client_name','supplier_name','supplier_phone','supplier_email','route','currency','supplier_currency','invoice_reference','notes'] as $field) {
                    if ((string)($data[$field]??'') !== (string)($existing->$field??'')) throw ValidationException::withMessages(['request_key'=>'This form was already saved with different details. Open the saved transaction or start a new one.']);
                }
                $savedBasis = json_decode($existing->fx_snapshot, true, 512, JSON_THROW_ON_ERROR)['amount_basis'] ?? 'send';
                $savedAmount = $basis === 'receive' ? $existing->supplier_amount : $existing->amount;
                if ($savedBasis !== $basis || bccomp((string) $data[$inputField], (string) $savedAmount, 2) !== 0) {
                    throw ValidationException::withMessages([$inputField => 'This form was already saved with a different amount or calculation method. Start a new transaction.']);
                }
                $createdDetails = DB::table('fcp_events')->where('transaction_id', $existing->id)
                    ->where('event', 'created')->orderBy('id')->value('details');
                $savedFee = $createdDetails ? (json_decode($createdDetails, true, 512, JSON_THROW_ON_ERROR)['fee_override'] ?? []) : [];
                if (($savedFee['applied_bps'] ?? null) !== $overrideBps || ($savedFee['reason'] ?? null) !== $feeReason) {
                    throw ValidationException::withMessages(['fee_percent' => 'This form was already saved with a different handling fee or reason.']);
                }
                return $existing->id;
            }
            if (!empty($data['client_id'])) {
                $client = app(SalesAccess::class)->customers($r->user(), (int) $data['branch_id'])->find($data['client_id']);
                if (!$client || $client->name !== $data['client_name']) {
                    throw ValidationException::withMessages(['client_name' => 'Search again and select the customer for this branch.']);
                }
            }
            if ((int)$settings->version !== (int)$data['settings_version']) throw ValidationException::withMessages([$inputField=>'FCP rates or fees changed. Review the updated total before saving.']);
            $fx=$this->ledger->exchange($data['currency'],$data['supplier_currency'],$this->ledger->baseRates($settings));
            if (bccomp((string)$data['expected_rate'],$fx['exchange_rate'],12)!==0) throw ValidationException::withMessages(['supplier_currency'=>'The exchange rate changed. Reload and review the converted amount before saving.']);
            $defaultBps = (int) $settings->fee_bps;
            $bill = $this->ledger->priceTransfer($data, $fx, $overrideBps ?? $defaultBps);
            unset($data['settings_version'],$data['expected_rate'],$data['amount_basis'],$data['receiving_amount'],$data['amount']);
            $values=array_merge($data,$bill,['created_by'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]);
            $id=$this->ledger->insertTransaction($values);
            if ($overrideBps !== null) {
                $values['fee_override'] = ['default_bps' => $defaultBps, 'applied_bps' => $overrideBps, 'reason' => $feeReason];
            }
            $this->ledger->event($r->user(),$id,'created',$values);
            return $id;
        });
        return redirect()->route('fcp.show',$id)->with('success','FCP transaction saved. Supplier payment is pending.');
    }
    public function show(Request $r,int $id)
    {
        $this->authorizeAction($r);
        $record=$this->ledger->withSupplierReceiptCount($this->ledger->query($r->user()))->where('id',$id)->first(); abort_unless($record,404);
        $events=DB::table('fcp_events')->leftJoin('users','users.id','=','fcp_events.actor_id')->where('transaction_id',$id)->orderByDesc('fcp_events.id')->get(['fcp_events.*','users.name as actor']);
        return view('fcp::show',['record'=>$record,'events'=>$events,'ledger'=>$this->ledger]);
    }

    public function edit(Request $request, int $id)
    {
        $this->authorizeAction($request);
        $record = $this->ledger->query($request->user())->find($id);
        abort_unless($record, 404);
        abort_unless($this->ledger->canMaintain($request->user(), $record), 403);
        $editableTerms = $this->ledger->canChangeTerms($record);
        $snapshot = json_decode($record->fx_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $basis = $snapshot['amount_basis'] ?? 'send';
        $currencies = DB::table('currencies')->where('status', 1)->orderBy('code')->pluck('code');
        $branches = $editableTerms ? $this->branches($request->user()) : collect();
        $settingsVersion = DB::table('fcp_settings')->where('id', 1)->value('version');

        return view('fcp::edit', compact('record', 'editableTerms', 'basis', 'currencies', 'branches', 'settingsVersion'));
    }

    public function update(Request $request, int $id)
    {
        $this->authorizeAction($request);
        $data = $request->validate([
            'version'=>'required|integer|min:1', 'reason'=>'required|string|min:5|max:500',
            'invoice_reference'=>'nullable|string|max:100', 'notes'=>'nullable|string|max:2000',
        ]);
        DB::transaction(function () use ($request, $data, $id) {
            $record = $this->ledger->lock($request->user(), $id, (int) $data['version']);
            abort_unless($this->ledger->canMaintain($request->user(), $record), 403);
            $changes = array_intersect_key($data, array_flip(['invoice_reference', 'notes']));
            if ($this->ledger->canChangeTerms($record)) {
                $changes += $this->editedTerms($request, $record);
            } else {
                $request->validate(array_fill_keys(
                    ['branch_id','client_name','supplier_name','supplier_phone','supplier_email','route','currency','supplier_currency','amount_basis','principal'],
                    'prohibited'
                ));
            }
            $changes = array_filter($changes, fn ($value, $key) => (string) $value !== (string) $record->$key, ARRAY_FILTER_USE_BOTH);
            if (!$changes) return;

            DB::table('fcp_transactions')->where('id', $id)->update($changes + ['version'=>$record->version + 1, 'updated_at'=>now()]);
            $this->ledger->event($request->user(), $id, 'edited', [
                'before'=>array_intersect_key((array) $record, $changes), 'after'=>$changes, 'reason'=>$data['reason'],
            ]);
        }, 3);

        return redirect()->route('fcp.show', $id)->with('success', 'FCP transaction updated.');
    }

    private function editedTerms(Request $request, object $record): array
    {
        $active = DB::table('currencies')->where('status', 1)->pluck('code');
        $data = $request->validate([
            'branch_id'=>['sometimes','required','integer',Rule::in($this->branches($request->user())->pluck('id')->all())],
            'client_name'=>'required|string|max:160', 'supplier_name'=>'required|string|max:160',
            'supplier_phone'=>['nullable','string','max:32','regex:/^\+[1-9][0-9 ()-]{7,30}$/D'],
            'supplier_email'=>'nullable|email|max:254', 'route'=>'required|in:China,Dubai',
            'currency'=>['required', Rule::in($active->concat([$record->currency])->all())],
            'supplier_currency'=>['required', Rule::in($active->concat([$record->supplier_currency])->all())],
            'amount_basis'=>'required|in:send,receive', 'principal'=>['required','regex:/^\d{1,10}(\.\d{1,2})?$/D','numeric','gt:0'],
            'settings_version'=>'required|integer',
        ]);
        if (!empty($data['supplier_phone'])) {
            $data['supplier_phone'] = preg_replace('/[ ()-]/', '', $data['supplier_phone']);
            if (!preg_match('/^\+[1-9][0-9]{7,14}$/D', $data['supplier_phone'])) {
                throw ValidationException::withMessages(['supplier_phone'=>'Enter a valid supplier phone number with its country code.']);
            }
        }
        $snapshot = json_decode($record->fx_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $oldBasis = $snapshot['amount_basis'] ?? 'send';
        $sameCurrencies = $data['currency'] === $record->currency && $data['supplier_currency'] === $record->supplier_currency;
        $changes = array_diff_key($data, array_flip(['settings_version','principal','amount_basis']));
        if ($data['client_name'] !== $record->client_name || (int) ($data['branch_id'] ?? $record->branch_id) !== (int) $record->branch_id) {
            $changes['client_id'] = null;
        }
        if ($sameCurrencies && $data['amount_basis'] === $oldBasis
            && bccomp($data['principal'], $oldBasis === 'send' ? $record->amount : $record->supplier_amount, 2) === 0) {
            return $changes;
        }
        $sources = $snapshot['sources'] ?? [];
        $hasSavedRates = ($record->currency === 'USD' || isset($sources['USD/'.$record->currency]))
            && ($record->supplier_currency === 'USD' || isset($sources['USD/'.$record->supplier_currency]));
        if ($sameCurrencies && ($data['amount_basis'] === 'send' || $record->currency === $record->supplier_currency || $hasSavedRates)) {
            unset($snapshot['amount_basis'], $snapshot['rounding']);
            $fx = ['exchange_rate'=>$record->exchange_rate, 'fx_snapshot'=>json_encode($snapshot, JSON_THROW_ON_ERROR)];
        } else {
            $settings = DB::table('fcp_settings')->where('id', 1)->lockForUpdate()->first();
            if ((int) $settings->version !== (int) $data['settings_version']) {
                throw ValidationException::withMessages(['principal'=>'Exchange rates changed. Reload the form before saving.']);
            }
            $fx = $this->ledger->exchange($data['currency'], $data['supplier_currency'], $this->ledger->baseRates($settings));
        }
        $data[$data['amount_basis'] === 'send' ? 'amount' : 'receiving_amount'] = $data['principal'];

        return $changes + $this->ledger->priceTransfer($data, $fx, (int) $record->fee_bps);
    }

    public function destroy(Request $request, int $id)
    {
        $this->authorizeAction($request);
        $data = $request->validate(['version'=>'required|integer|min:1', 'reason'=>'required|string|min:5|max:500']);
        DB::transaction(function () use ($request, $data, $id) {
            $record = $this->ledger->lock($request->user(), $id, (int) $data['version']);
            abort_unless($this->ledger->canMaintain($request->user(), $record), 403);
            if (!$this->ledger->canChangeTerms($record)) {
                throw ValidationException::withMessages(['reason'=>'A transaction with a funding or supplier payment record cannot be deleted.']);
            }
            DB::table('fcp_transactions')->where('id', $id)->update([
                'status'=>'deleted', 'version'=>$record->version + 1, 'updated_at'=>now(),
            ]);
            $this->ledger->event($request->user(), $id, 'deleted', [
                'reference'=>FcpLedger::transactionReference($record), 'reason'=>$data['reason'],
            ]);
        }, 3);

        return redirect()->route('fcp.index')->with('success', 'FCP transaction deleted. Its audit history was retained.');
    }

    public function receipt(Request $request, int $id, int $version, FcpReceiptImage $image)
    {
        $this->authorizeAction($request);
        $download = $request->boolean('download');
        $record = $this->ledger->query($request->user())->where('id', $id)
            ->where('version', $version)->where(function ($query) use ($download) {
                $query->where(fn ($paid) => $paid->where('status', 'paid')->whereNotNull('received_at'));
                if ($download) $query->orWhere('status', 'pending');
            })->first();
        abort_unless($record, 404);

        $confirmed = $record->status === 'paid';
        $number = FcpLedger::transactionReference($record).'-R'.$version;
        $amounts = $confirmed ? $this->ledger->receiptAmountsInUsd($record) : [];
        $logoName = $image->usesTodayCargoLogo($record) ? 'Today Cargo' : 'New World Cargo';
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if (!$download) {
            $branch = Branch::whereKey($record->branch_id)->value('name');
            $logo = asset($image->logoAsset($record));
            return response(view('fcp::receipt', compact('record', 'number', 'branch', 'download', 'logo', 'logoName', 'amounts')), 200, $headers);
        }

        $options = new Options([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
            'defaultMediaType' => 'print',
        ]);
        $options->setChroot(public_path('assets/lte'));
        $pdf = new Dompdf($options);
        if ($confirmed) {
            $branch = Branch::whereKey($record->branch_id)->value('name');
            $logo = public_path($image->logoAsset($record));
            $pdf->loadHtml(view('fcp::receipt', compact('record', 'number', 'branch', 'download', 'logo', 'logoName', 'amounts'))->render());
            $pdf->setPaper('A4');
        } else {
            $png = $image->render($record, $this->receiptImageBranch((int) $record->branch_id));
            [$width, $height] = getimagesizefromstring($png);
            $pageWidth = 595.28;
            $pageHeight = round($pageWidth * $height / $width, 3);
            $pdf->setPaper([0, 0, $pageWidth, $pageHeight]);
            $pdf->loadHtml('<!doctype html><html lang="en"><head><style>@page{margin:0}body{margin:0}img{position:fixed;top:0;left:0;width:100%}</style></head>'
                .'<body><img alt="Supplier payment summary" src="data:image/png;base64,'.base64_encode($png).'"></body></html>');
        }
        $pdf->render();

        return response($pdf->output(), 200, $headers + [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$number.($confirmed ? '' : '-summary').'.pdf"',
        ]);
    }

    public function receiptImage(Request $request, int $id, int $version, FcpReceiptImage $image)
    {
        $this->authorizeAction($request);
        $record = $this->ledger->query($request->user())->where('id', $id)->where('version', $version)
            ->whereIn('status', ['pending', 'paid'])->first();
        abort_unless($record, 404);

        $branch = $this->receiptImageBranch((int) $record->branch_id);
        $document = $record->status === 'paid' && $record->received_at ? 'receipt' : 'summary';
        $filename = FcpLedger::transactionReference($record)."-R{$version}-{$document}.png";

        return response($image->render($record, $branch), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function receiptImageBranch(int $branchId): ?object
    {
        return DB::table('branches')->leftJoin('countries', 'countries.id', '=', 'branches.country_id')
            ->where('branches.id', $branchId)->first(['branches.name', 'countries.name as country_name']);
    }

    public function paid(Request $r,int $id)
    {
        $this->authorizeAction($r,'confirm-paid');
        $data=$r->validate(['version'=>'required|integer','confirmed'=>'accepted','received_at'=>'required|date_format:Y-m-d\TH:i|before_or_equal:now','payment_reference'=>'required|string|max:160']);
        DB::transaction(function()use($r,$id,$data){
            $row=$this->ledger->lock($r->user(),$id,(int)$data['version']);
            if ($row->status==='paid') return;
            $date=\Carbon\Carbon::parse($data['received_at']);
            DB::table('fcp_transactions')->where('id',$id)->update(['status'=>'paid','received_at'=>$date,'payment_reference'=>$data['payment_reference'],'paid_by'=>$r->user()->id,'version'=>$row->version+1,'updated_at'=>now()]);
            $this->ledger->event($r->user(),$id,'supplier_received',['previous_status'=>$row->status,'received_at'=>$date->toDateTimeString(),'reference'=>$data['payment_reference'],'amount'=>$row->supplier_amount,'currency'=>$row->supplier_currency]);
        });
        return redirect()->route('fcp.show', $id)->with('success', 'Supplier payment confirmed. The receipt is ready to print.');
    }
    public function fee(Request $r,int $id)
    {
        abort_unless($this->ledger->canOverrideFee($r->user()), 403);
        $data=$r->validate(['version'=>'required|integer','fee_percent'=>['required','numeric','between:0,100','regex:/^\d{1,3}(\.\d{1,2})?$/D'],'reason'=>'required|string|min:5|max:500']);
        DB::transaction(function()use($r,$id,$data){
            $row=$this->ledger->lock($r->user(),$id,(int)$data['version']);
            if ($row->status==='paid' || $row->funded_at) throw ValidationException::withMessages(['fee_percent'=>'Fees are locked after payment is confirmed.']);
            $bps = (int) round((float) $data['fee_percent'] * 100);
            $snapshot = json_decode($row->fx_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $values = ($snapshot['rounding'] ?? null) === 'usd_first'
                ? $this->ledger->calculatePayoutBill((string) $row->supplier_amount, $snapshot['sources']['USD/'.$row->currency] ?? '1', $snapshot['sources']['USD/'.$row->supplier_currency] ?? '1', $bps)
                : $this->ledger->calculate($row->amount, $bps);
            DB::table('fcp_transactions')->where('id',$id)->update(array_merge($values,['version'=>$row->version+1,'updated_at'=>now()]));
            $this->ledger->event($r->user(),$id,'fee_changed',['before'=>['fee_bps'=>$row->fee_bps,'handling_fee'=>$row->handling_fee,'total_funds'=>$row->total_funds],'after'=>$values,'reason'=>$data['reason']]);
        });
        return back()->with('success','Handling fee and total updated.');
    }
    public function reopen(Request $r,int $id)
    {
        $this->authorizeAction($r,'supervise');
        $data=$r->validate(['version'=>'required|integer','reason'=>'required|string|min:5|max:500']);
        DB::transaction(function()use($r,$id,$data){
            $row=$this->ledger->lock($r->user(),$id,(int)$data['version']);
            if ($row->status!=='paid') throw ValidationException::withMessages(['reason'=>'Only paid transactions can be reopened.']);
            $this->ledger->event($r->user(),$id,'reopened',['reason'=>$data['reason'],'previous_payment_reference'=>$row->payment_reference,'previous_received_at'=>$row->received_at,'previous_paid_by'=>$row->paid_by]);
            DB::table('fcp_transactions')->where('id',$id)->update(['status'=>'pending','paid_by'=>null,'received_at'=>null,'payment_reference'=>null,'version'=>$row->version+1,'updated_at'=>now()]);
        });
        return back()->with('success','Reopened. The previous confirmation remains in the history.');
    }
    public function settings(Request $r)
    {
        $this->authorizeAction($r,'supervise');
        $data=$r->validate(['version'=>'required|integer','fee_percent'=>['required','numeric','between:0,100','regex:/^\d{1,3}(\.\d{1,2})?$/D'],'reason'=>'required|string|min:5|max:500']);
        DB::transaction(function()use($r,$data){
            $row=DB::table('fcp_settings')->where('id',1)->lockForUpdate()->first();
            if ((int)$row->version!==(int)$data['version']) throw ValidationException::withMessages(['version'=>'The default fee changed. Reload before trying again.']);
            $bps=(int)round((float)$data['fee_percent']*100);
            DB::table('fcp_settings')->where('id',1)->update(['fee_bps'=>$bps,'version'=>$row->version+1,'updated_at'=>now()]);
            $this->ledger->event($r->user(),null,'default_fee_changed',['before'=>$row->fee_bps,'after'=>$bps,'reason'=>$data['reason']]);
        });
        return back()->with('success','Default fee updated for new transactions only.');
    }
    public function publicRate(Request $r)
    {
        $settings=DB::table('fcp_settings')->find(1);
        $response=response()->json(array_merge(['fee_bps'=>(int)$settings->fee_bps,'version'=>(int)$settings->version,'routes'=>['Dubai','China']],$this->ledger->rates($settings)))->header('Cache-Control','no-store')->header('Vary','Origin');
        if (in_array($r->header('Origin'),['https://www.newworldcargo.com','https://newworldcargo.com','https://app.newworldcargo.com'],true)) $response->header('Access-Control-Allow-Origin',$r->header('Origin'));
        return $response;
    }

    public function saveExchangeRates(Request $request)
    {
        abort_unless($this->ledger->canEditExchangeRates($request->user()), 403);
        $currencies = $this->ledger->exchangeCurrencies();
        $data = $request->validate([
            'fx_version' => 'required|integer',
            'fx_rates' => ['required', 'array:'.$currencies->implode(',')],
            'fx_rates.*' => ['nullable', 'numeric', 'gt:0', 'regex:/^\d{1,12}(\.\d{1,12})?$/D'],
        ]);

        DB::transaction(function () use ($request, $data) {
            $settings = DB::table('fcp_settings')->where('id', 1)->lockForUpdate()->first();
            if ((int) $settings->version !== (int) $data['fx_version']) {
                throw ValidationException::withMessages(['fx_version' => 'FCP settings changed. Review the current rates before saving.']);
            }

            $before = $this->ledger->baseRates($settings);
            $rates = $before;
            foreach ($data['fx_rates'] as $currency => $rate) {
                if ($rate === null) {
                    unset($rates[$currency]);
                } else {
                    $rates[$currency] = rtrim(rtrim(bcadd((string) $rate, '0', 12), '0'), '.');
                }
            }
            if ($rates === $before) return;

            DB::table('fcp_settings')->where('id', 1)->update([
                'fx_rates' => json_encode($rates, JSON_THROW_ON_ERROR),
                'version' => $settings->version + 1,
                'updated_at' => now(),
            ]);
            $this->ledger->event($request->user(), null, 'exchange_rates_changed', ['before' => $before, 'after' => $rates]);
        }, 3);

        if ($request->boolean('from_exchange_dialog')) {
            return back()->with('success', 'FCP exchange rates saved.')->with('show_fcp_exchange_rates', true);
        }
        if ($request->boolean('from_currencies_page')) {
            return back()->with('fcp_currency_rates_saved', 'FCP exchange rates saved.');
        }

        return redirect(route('fcp.index').'#fcp-exchange-rates')->with('success', 'FCP exchange rates saved.');
    }
    public function export(Request $r)
    {
        $this->authorizeAction($r,'export');
        $query=$this->filtered($r);
        if ((clone $query)->count()>10000) throw ValidationException::withMessages(['from'=>'Choose a shorter date range to export up to 10,000 transactions at a time.']);
        $book=new Spreadsheet(); $sheet=$book->getActiveSheet(); $sheet->setTitle('FCP transactions');
        $sheet->fromArray(['Reference','Created','Branch ID','Client','Supplier','Route','Currency','Amount','Handling %','Handling fee','Total funds','Status','Invoice reference','Supplier received at','Payment reference','Confirmed by user ID','Supplier currency','Supplier amount','Exchange rate'],null,'A1');
        $line=2;
        foreach($query->orderBy('id')->cursor() as $row) {
            $values=[FcpLedger::transactionReference($row),$row->created_at,$row->branch_id,$row->client_name,$row->supplier_name,$row->route,$row->currency,$row->amount,$row->fee_bps/100,$row->handling_fee,$row->total_funds,$row->status,$row->invoice_reference,$row->received_at,$row->payment_reference,$row->paid_by,$row->supplier_currency,$row->supplier_amount,$row->exchange_rate];
            foreach($values as $i=>$value) $sheet->setCellValueExplicitByColumnAndRow($i+1,$line,$value??'',in_array($i,[7,8,9,10,17,18],true)?DataType::TYPE_NUMERIC:DataType::TYPE_STRING);
            $line++;
        }
        $sheet->freezePane('A2'); $sheet->setAutoFilter('A1:S'.max(1,$line-1)); $sheet->getStyle('A1:S1')->getFont()->setBold(true);
        if($line>2) $sheet->getStyle('H2:K'.($line-1))->getNumberFormat()->setFormatCode('0.00');
        foreach(range('A','S') as $col) $sheet->getColumnDimension($col)->setWidth(22);
        $this->ledger->event($r->user(),null,'exported',['filters'=>$r->only(['q','route','status','currency','from','until']),'rows'=>$line-2]);
        return response()->streamDownload(function()use($book){ (new Xlsx($book))->save('php://output'); $book->disconnectWorksheets(); },'FCP-transactions-'.now()->format('Y-m-d').'.xlsx',['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
