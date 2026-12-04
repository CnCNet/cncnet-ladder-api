<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Account\AccountDeletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\Exceptions\JWTException;
use Illuminate\Support\Facades\Validator;

class ApiAuthController extends Controller
{
    public function __construct()
    {
    }

    /**
     * Refuses token issuance for anonymized (401) and pending-deletion (403) accounts.
     */
    private function refusal(User $user): ?JsonResponse
    {
        if ($user->isAnonymized())
        {
            return response()->json(['error' => 'account_deleted'], 401);
        }

        $scheduledFor = app(AccountDeletionService::class)->pendingUntil($user);
        if ($scheduledFor)
        {
            return response()->json([
                'error' => 'account_pending_deletion',
                'message' => 'Your account is scheduled for deletion on ' . $scheduledFor->copy()->utc()->format('Y-m-d H:i') . ' UTC. ' .
                    'Log in at https://ladder.cncnet.org to cancel.',
            ], 403);
        }

        return null;
    }

    public function getAuth(Request $request)
    {
        $user = Auth::user();
        if ($refusal = $this->refusal($user))
        {
            return $refusal;
        }
        $user_name = $user->name;
        $token = JWTAuth::fromUser($user);
        return response()->json(compact('token', 'user_name'));
    }

    public function putAuth(Request $request, $player = null)
    {
    }

    public function refresh(Request $request)
    {
        try
        {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user)
            {
                throw new \Exception('user_not_found');
            }
            else
            {
                if ($refusal = $this->refusal($user))
                {
                    return $refusal;
                }

                $email = $user->email;
                $token = JWTAuth::parseToken()->refresh();
                return response()->json(['token' => $token, 'email' => $user->email, 'name' => $user->name]);
            }
        }
        catch (\Exception $e)
        {
            $response = response(['error' => "{$e}"], 401);
            $response->headers->set('WWW-Authenticate', 'post email password');
            return $response;
        }
    }

    public function login(Request $request)
    {
        $email = $request->email;
        if (str_contains($email, " "))
        {
            // Assume qm client has stripped + from email request
            $email = str_replace(" ", "+", $email);
        }

        $validator = Validator::make(["email" => $email, "password" => $request->password], [
            'email' => 'required|string|email|max:255',
            'password' => 'required'
        ]);

        if ($validator->fails())
        {
            return response()->json($validator->errors(), 400);
        }

        $credentials = ["email" => $email, "password" => $request->password];

        try
        {
            if (!$token = JWTAuth::attempt($credentials))
            {
                return response()->json(['error' => 'invalid_credentials'], 401);
            }
        }
        catch (JWTException $e)
        {
            return response()->json(['error' => 'could_not_create_token'], 500);
        }
        $request->headers->set('Authorization', "Bearer $token");
        $user = JWTAuth::parseToken()->authenticate();
        if ($refusal = $this->refusal($user))
        {
            JWTAuth::setToken($token)->invalidate();
            return $refusal;
        }
        return response()->json(['token' => $token, 'email' => $user->email, 'name' => $user->name]);
    }
}
