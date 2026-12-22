<?php

namespace App\Http\Controllers;

use App\Http\Requests;
use App\Http\Controllers\Controller;

use App\User;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Session;
use Redirect;
use Auth;
use Image;

use App\Services\EmailService;
use Illuminate\Support\Facades\Validator;

class UserController extends Controller
{

    public function __construct()
    {
        $this->middleware('auth');
        // $this->middleware('auth', ['only' => 'create']);
    }

    /**
     * Display a listing of the resource.
     *
     * @return void
     */
    public function index(Request $request)
    {
        $this->authorizeUserManagement();

        $user = User::paginate(15);
        return view('user.index', compact('user'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return void
     */
    public function create(Request $request)
    {
        $this->authorizeUserManagement();

        $roleOptions = $this->roleOptions();
        return view('user.create', compact('roleOptions'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return void
     */
    public function store(Request $request)
    {
        $this->authorizeUserManagement();

        $validator = Validator::make($request->all(), [
            'name' => 'required|max:255',
            'email' => 'required|email|max:255',
            'role' => 'required|in:user,admin,branch_manager,farm_operator',
            'access_token' => 'required|max:255',
        ]);
        if ($validator->fails()) {
            return Redirect::back()->withErrors($validator)->withInput();
        }

        $user = User::whereEmail($request->email)->first();

        if ($user) {
            return Redirect::back()->withErrors( 'User with the same email already exist.' );
        }

        $data = $request->only(['name', 'email', 'role', 'access_token']);
        $data['password'] = bcrypt($this->getToken(8, Carbon::today()->timestamp));

        $user = User::create($data);

        $data = [
            'user'      => $user,
            'admin'     => \Auth::user(),
            'password'  => $this->getToken(8, Carbon::today()->timestamp)
        ];
        return redirect('user');

        // EmailService::sendWelcomeEmail($data, $user);

        // return redirect('user');
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     *
     * @return void
     */
    public function show($id)
    {
        $this->authorizeUserManagement();

        $user = User::findOrFail($id);

        return view('user.show', compact('user'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     *
     * @return void
     */
    public function edit($id)
    {
        $this->authorizeUserManagement();
        $user = User::findOrFail($id);

        $roleOptions = $this->roleOptions();
        return view('user.edit', compact('user', 'roleOptions'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  int  $id
     *
     * @return void
     */
    public function update($id, Request $request)
    {
        $this->authorizeUserManagement();
        $validator = Validator::make($request->all(), [
            'name' => 'required|max:255',
            'role' => 'required|in:user,admin,branch_manager,farm_operator',
            'access_token' => 'required|max:255',
        ]);
        if ($validator->fails()) {
            return Redirect::back()->withErrors($validator)->withInput();
        }

        $user = User::findOrFail($id);
        $newRole = strtolower(trim((string) $request->input('role')));
        if ($user->hasRole('admin') && $newRole !== 'admin' && $this->adminCount() <= 1) {
            return Redirect::back()->withErrors(['role' => 'At least one administrator must remain in Botkeeping.'])->withInput();
        }

        $user->name = $request->input('name');
        $user->access_token = $request->input('access_token');
        $user->role = $newRole;
        $user->save();

        return redirect('user');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     *
     * @return void
     */
    public function destroy($id)
    {
        $this->authorizeUserManagement();
        $user = User::findOrFail($id);
        if ($user->hasRole('admin') && $this->adminCount() <= 1) {
            return Redirect::back()->withErrors(['role' => 'The last administrator cannot be deleted.']);
        }
        if (Auth::user() && (int) Auth::user()->id === (int) $user->id) {
            return Redirect::back()->withErrors(['user' => 'You cannot delete your own active account.']);
        }

        $user->delete();

        Session::flash('flash_message', 'User deleted!');

        return redirect('user');
    }

    private function authorizeUserManagement()
    {
        if (!Auth::user() || !Auth::user()->hasRole('admin')) {
            abort(403);
        }
    }

    private function roleOptions()
    {
        return [
            'user' => 'User',
            'admin' => 'Admin',
            'branch_manager' => 'Branch Manager',
            'farm_operator' => 'Farm Operator',
        ];
    }

    private function adminCount()
    {
        return User::whereRaw('LOWER(TRIM(role)) = ?', ['admin'])->count();
    }

    private function getToken($length, $seed)
    {
        $token = "";
        $codeAlphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
        $codeAlphabet.= "0123456789";

        mt_srand($seed);

        for($i=0;$i<$length;$i++){
            $token .= $codeAlphabet[mt_rand(0,strlen($codeAlphabet)-1)];
        }
        return $token;
    }

    public function getAccessToken(Request $request)
    {
        return $this->getToken(15, time());
    }
    
    public function getProfile()
    {
        $user = Auth::user();
        return view('user.profile', compact('user'));
    }
    
    public function postProfile(Request $request)
    {
        $user = Auth::user();
        
        $rules = [ 'avatar' => 'max:3500', ];
        
        /* Add below rules only if one the these fields are filled in */
        $update_password = false;
        if( !empty( $request->password ) || !empty( $request->password_confirmation ) ) {
            $rules[ 'password' ] = 'required|same:password_confirmation';
            $update_password = true;
        }
        
        $validator = Validator::make($request->all(), $rules);
        
        if ($validator->fails()){
            return view('user.profile', compact('user'))
                ->withErrors($validator);
        }
        
        /* File */
        if($request->file('avatar')){
            ini_set('memory_limit','-1');
            
            $avatar = $request->file('avatar');
            
            $filename = strtolower( $avatar->getClientOriginalName() );
            $filename = time() . '-' . $filename;
            
            Image::make($avatar)->resize(150, 150)->save( public_path("uploads/images/{$filename}") );
            
            $user->avatar = $filename;
        }
        
        /* Update the user's password */
        if( $update_password ) {
            $user->password = bcrypt( $request->password );
        }
        
        $user->name = $request->name;
        $user->save();
        
        Session::flash('flash_message', 'Profile updated!');
        
        return view('user.profile', compact('user'));
    }
}
