<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Hash;


class UserController extends Controller
{
    
    private function recordBalanceChange(User $user, $before, ?string $note): void
    {
        $delta = round($user->balance - $before, 2);
        if ($delta == 0) {
            return;
        }
        WalletTransaction::create([
            'user_id' => $user->id,
            'admin_id' => auth('admin')->id() ?? auth()->id(),
            'amount' => abs($delta),
            'type_of_transaction' => $delta > 0 ? 1 : 2,
            'note' => $note,
        ]);
    }

    public function index()
    {
        // Get users with pagination (15 users per page)
        $users = User::orderBy('created_at', 'desc')->paginate(15);
        
        return view('admin.users.index', compact('users'));
    }

 
    public function create()
    {
        return view('admin.users.create');
    }

   
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'phone' => 'required|string|unique:users',
             'password' => 'required',
            'email' => 'nullable|email|unique:users',
            'photo' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
            'fcm_token' => 'nullable|string',
            'balance' => 'nullable|numeric',
            'balance_note' => 'nullable|string|max:255',
            'activate' => 'nullable|in:1,2',
            'user_id' => 'nullable|exists:users,id',
        ]);

        if ($validator->fails()) {
            return redirect()
                ->route('users.create')
                ->withErrors($validator)
                ->withInput();
        }

        $userData = $request->only(['name', 'phone', 'email', 'fcm_token', 'balance', 'activate', 'user_id', 'referral_code']);
        
        // Generate a referral code if not provided
        if (!isset($userData['referral_code'])) {
            $userData['referral_code'] = Str::random(8);
        }

        // Handle photo upload
        if ($request->has('photo')) {
                $the_file_path = uploadImage('assets/admin/uploads', $request->photo);
                 $userData['photo'] = $the_file_path;
        }

        $userData['password'] = Hash::make($request->password);

        DB::transaction(function () use ($userData, $request) {
            $user = User::create($userData);
            $this->recordBalanceChange($user, 0, $request->input('balance_note'));
        });

        return redirect()
            ->route('users.index')
            ->with('success', 'User created successfully');
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $user = User::findOrFail($id);
        
        return view('admin.users.show', compact('user'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        $user = User::findOrFail($id);
        
        return view('admin.users.edit', compact('user'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'password' => 'nullable',
            'phone' => 'sometimes|string|unique:users,phone,' . $id,
            'email' => 'nullable|email|unique:users,email,' . $id,
            'photo' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
            'fcm_token' => 'nullable|string',
            'balance' => 'nullable|numeric',
            'balance_note' => 'nullable|string|max:255',
            'activate' => 'nullable|in:1,2',
            'user_id' => 'nullable|exists:users,id',
        ]);

        if ($validator->fails()) {
            return redirect()
                ->route('users.edit', $id)
                ->withErrors($validator)
                ->withInput();
        }

        $userData = $request->only(['name', 'phone', 'email', 'fcm_token', 'balance', 'activate', 'user_id', 'referral_code']);
        $oldActivate = $user->activate;

        // Handle photo upload
          if ($request->has('photo')) {
                $the_file_path = uploadImage('assets/admin/uploads', $request->photo);
                $userData['photo'] = $the_file_path;
        }
        
        if ($request->filled('password')) {
              $userData['password'] = Hash::make($request->password);
        }
    
        DB::transaction(function () use ($user, $userData, $request) {
            $locked = User::lockForUpdate()->findOrFail($user->id);
            $before = $locked->balance;
            if ($request->has('original_balance') && (float) $request->original_balance !== (float) $before) {
                if ((float) $request->balance !== (float) $request->original_balance) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'balance' => 'The balance changed. Reload the user before editing it.',
                    ]);
                }
                unset($userData['balance']);
            }
            $locked->update($userData);
            $this->recordBalanceChange($locked, $before, $request->input('balance_note'));
        });

        if ($request->has('activate') && (int) $oldActivate !== (int) $user->activate) {
            $this->notifyUserAccountStatusChange($user);
        }

        return redirect()
            ->route('users.index')
            ->with('success', 'User updated successfully');
    }

   
    public function destroy($id)
    {
        $user = User::findOrFail($id);
        
        
        $user->delete();

        return redirect()
            ->route('users.index')
            ->with('success', 'User deleted successfully');
    }

    public function updateWallet(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'amount' => 'required|numeric|min:0.01',
            'type_of_transaction' => 'required|in:1,2',
            'note' => 'nullable|string|max:500'
        ]);

        DB::beginTransaction();
        
        try {
            $user = User::lockForUpdate()->findOrFail($request->user_id);
            $amount = $request->amount;
            $transactionType = $request->type_of_transaction;
            
            // Calculate new balance
            if ($transactionType == 1) {
                // Add to wallet
                $newBalance = $user->balance + $amount;
            } else {
                // Deduct from wallet
                $newBalance = $user->balance - $amount;
            }
            
            // Update user balance
            $user->balance = $newBalance;
            $user->save();
            
            // Create wallet transaction record
            WalletTransaction::create([
                'user_id' => $user->id,
                'admin_id' => auth()->user()->id, // Assuming admin is logged in
                'amount' => $amount,
                'type_of_transaction' => $transactionType,
                'note' => $request->note
            ]);
            
            DB::commit();
            
            $message = $transactionType == 1 ? 
                "Successfully added JD" . number_format($amount, 2) . " to " . $user->name . "'s wallet." :
                "Successfully deducted JD" . number_format($amount, 2) . " from " . $user->name . "'s wallet.";
                
            return redirect()->back()->with('success', $message);
            
        } catch (\Exception $e) {
            DB::rollback();
            return redirect()->back()->with('error', 'An error occurred while updating the wallet: ' . $e->getMessage());
        }
    }

    private function notifyUserAccountStatusChange(User $user): void
    {
        [$title, $body] = match ((int) $user->activate) {
            1 => ['Account Activated', 'Your account has been activated successfully. You can now use the app normally.'],
            2 => ['Account Deactivated', 'Your account has been deactivated. Please contact support if you need help restoring access.'],
            default => ['Account Updated', 'Your account status has been updated.'],
        };

        app(NotificationService::class)->notifyUser(
            $user->id,
            $title,
            $body,
            [
                'screen' => 'account',
                'key' => 'account',
                'account_status' => $user->activate,
            ]
        );
    }
}
