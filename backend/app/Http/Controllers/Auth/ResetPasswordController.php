<?php

namespace App\Http\Controllers\Auth;

use App\Support\StaffPasswordPolicy;
use App\Auth\AdminSessionIdentity;
use App\Http\Controllers\Controller;
use App\Rules\BcryptPasswordLength;
use App\Services\AdminPasswordService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Auth\ResetsPasswords;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules;

class ResetPasswordController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling password reset requests
    | and uses a simple trait to include this behavior. You're free to
    | explore this trait and override any methods you wish to tweak.
    |
    */

    use ResetsPasswords;

    /**
     * Where to redirect users after resetting their password.
     *
     * @var string
     */
    protected $redirectTo = '/dashboard';

    public function __construct()
    {
        $this->middleware('guest');
    }

    protected function rules()
    {
        return [
            'token' => ['required', 'string'],
            'email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'confirmed', Rules\Password::min(StaffPasswordPolicy::MIN_LENGTH), new BcryptPasswordLength],
        ];
    }

    public function reset(Request $request, AdminPasswordService $passwords, AdminSessionIdentity $sessionIdentity)
    {
        $input = $request->validate($this->rules());
        ['status' => $status, 'user' => $user] = $passwords->reset($input['email'], $input['token'], $input['password']);
        if (! $user) {
            return $this->sendResetFailedResponse($request, $status);
        }

        event(new PasswordReset($user));
        $this->guard()->login($user);
        $sessionIdentity->pinPasswordSession($request, $user);

        return $this->sendResetResponse($request, $status);
    }
}
