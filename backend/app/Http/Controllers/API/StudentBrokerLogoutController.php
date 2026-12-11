<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Auth\StudentIdentityBroker;
use App\Services\DeviceLoginService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use UnexpectedValueException;

final class StudentBrokerLogoutController
{
    public function __invoke(Request $request, StudentIdentityBroker $broker, DeviceLoginService $devices): Response
    {
        $jwt = $request->input('logout_token');
        if (! is_string($jwt) || $jwt === '' || strlen($jwt) > 16384) {
            return response('', 400);
        }
        try {
            $key = $broker->logoutSession($jwt);
        } catch (InvalidArgumentException|UnexpectedValueException|\OutOfBoundsException) {
            return response('', 400);
        }
        $devices->revokeBrokerSession($key);

        return response('', 200)->header('Cache-Control', 'no-store');
    }
}
