<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Server-side bridge from verified Courses credentials to a Firebase session. */
class CoursesAppSignInController extends Controller
{
    public function signIn(Request $request)
    {
        // Read the raw JSON body explicitly: some Laravel 5.2/PHP server combinations
        // leave JSON fields out of Request::all(). The Flutter client sends JSON.
        $decodedInput = json_decode((string) $request->getContent(), true);
        $input = is_array($decodedInput) ? $decodedInput : $request->all();
        $validator = Validator::make($input, [
            'email' => 'required|email|max:254',
            'password' => 'required|string|max:1024',
        ]);
        if ($validator->fails()) {
            return $this->json(['message' => 'Enter a valid Courses email and password.'], 422);
        }

        $email = strtolower(trim((string) $input['email']));
        $password = (string) $input['password'];
        $secret = (string) config('services.courses_sso.secret');
        $coursesUrl = rtrim((string) config('services.courses_sso.base_url'), '/');
        $projectId = (string) config('services.firebase.project_id');
        $apiKey = (string) config('services.firebase.api_key');
        $credentialsPath = (string) config('services.firebase.service_account_credentials');

        if (strlen($secret) < 32 || $coursesUrl === '' || $projectId === '' ||
            $apiKey === '' || $credentialsPath === '') {
            return $this->json(['message' => 'Courses sign-in is not configured on the server.'], 503);
        }
        $coursesHost = parse_url($coursesUrl, PHP_URL_HOST);
        $coursesScheme = parse_url($coursesUrl, PHP_URL_SCHEME);
        $localHost = in_array($coursesHost, ['localhost', '127.0.0.1', '::1'], true);
        if ($coursesScheme !== 'https' && !($coursesScheme === 'http' && $localHost)) {
            return $this->json(['message' => 'Courses sign-in requires HTTPS.'], 503);
        }

        $courses = $this->requestJson(
            $coursesUrl . '/api/app-sign-in/',
            'POST',
            ['email' => $email, 'password' => $password],
            ['Authorization: Bearer ' . $secret]
        );
        if ($courses['status'] === 429) {
            return $this->json(['message' => 'Too many sign-in attempts. Try again later.'], 429);
        }
        if ($courses['status'] !== 200 || !isset($courses['data']['identity']) ||
            !is_array($courses['data']['identity'])) {
            if ($courses['status'] >= 500 || $courses['status'] === 0) {
                return $this->json(['message' => 'Courses sign-in is temporarily unavailable.'], 503);
            }
            return $this->json(['message' => 'The Courses email or password is incorrect.'], 401);
        }

        $identity = $courses['data']['identity'];
        $courseUserId = isset($identity['user_id']) && is_numeric($identity['user_id'])
            ? (int) $identity['user_id']
            : 0;
        $courseEmail = isset($identity['email']) && is_string($identity['email'])
            ? strtolower(trim($identity['email']))
            : '';
        $displayName = isset($identity['name']) && is_string($identity['name'])
            ? trim($identity['name'])
            : '';
        $courseRole = isset($identity['role']) && is_string($identity['role'])
            ? $identity['role']
            : '';
        $needsCustomerProfile = isset($identity['needs_customer_profile']) &&
            is_bool($identity['needs_customer_profile'])
            ? $identity['needs_customer_profile']
            : null;
        $rawCourseFirebaseUid = isset($identity['firebase_uid']) ? $identity['firebase_uid'] : null;
        if ($rawCourseFirebaseUid !== null && !is_string($rawCourseFirebaseUid)) {
            return $this->json(['message' => 'Courses returned an invalid sign-in response.'], 503);
        }
        $courseFirebaseUid = is_string($rawCourseFirebaseUid) ? trim($rawCourseFirebaseUid) : '';
        if ($courseUserId < 1 || $courseEmail !== $email || $displayName === '' || $courseRole !== 'student' ||
            $needsCustomerProfile === null) {
            return $this->json(['message' => 'Courses returned an invalid sign-in response.'], 503);
        }

        $serviceAccount = $this->readFirebaseServiceAccountCredentials($credentialsPath, $projectId);
        if ($serviceAccount === null) {
            return $this->json(['message' => 'Firebase token signing is not configured safely on the server.'], 503);
        }
        $uid = $courseFirebaseUid;
        if ($uid === '' || strlen($uid) > 128) {
            return $this->json(['message' => 'The Courses account is not linked safely.'], 409);
        }

        $customToken = $this->createFirebaseCustomToken($serviceAccount, $uid);
        if ($customToken === null) {
            return $this->json(['message' => 'Firebase token signing is temporarily unavailable.'], 503);
        }

        $signedIn = $this->requestJson(
            'https://identitytoolkit.googleapis.com/v1/accounts:signInWithCustomToken?key=' . rawurlencode($apiKey),
            'POST',
            ['token' => $customToken, 'returnSecureToken' => true]
        );
        $idToken = isset($signedIn['data']['idToken']) ? (string) $signedIn['data']['idToken'] : '';
        if ($signedIn['status'] !== 200 || $idToken === '' ||
            !isset($signedIn['data']['localId']) || $signedIn['data']['localId'] !== $uid) {
            return $this->json(['message' => 'Firebase could not start this App session.'], 503);
        }

        $updated = $this->requestJson(
            'https://identitytoolkit.googleapis.com/v1/accounts:update?key=' . rawurlencode($apiKey),
            'POST',
            [
                'idToken' => $idToken,
                'email' => $email,
                'emailVerified' => true,
                'displayName' => substr($displayName, 0, 120),
                'returnSecureToken' => true,
            ]
        );
        if ($updated['status'] !== 200) {
            return $this->json(['message' => 'The Courses account could not be linked to Firebase safely.'], 409);
        }

        $body = [
            'custom_token' => $customToken,
            'display_name' => substr($displayName, 0, 120),
            'needs_customer_profile' => $needsCustomerProfile,
        ];
        return $this->json($body, 200);
    }

    private function json(array $body, $status)
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store, private']);
    }

    private function readFirebaseServiceAccountCredentials($path, $firebaseProjectId)
    {
        $realPath = realpath($path);
        $publicPath = realpath(public_path());
        $appPath = realpath(base_path());
        if ($realPath === false || !is_file($realPath) || !is_readable($realPath) ||
            ($publicPath !== false && strpos($realPath, $publicPath . DIRECTORY_SEPARATOR) === 0) ||
            ($appPath !== false && strpos($realPath, $appPath . DIRECTORY_SEPARATOR) === 0)) {
            return null;
        }
        $credentials = json_decode(file_get_contents($realPath), true);
        if (!is_array($credentials) || empty($credentials['type']) ||
            $credentials['type'] !== 'service_account' || empty($credentials['client_email']) ||
            empty($credentials['private_key']) || empty($credentials['project_id']) ||
            $credentials['project_id'] !== $firebaseProjectId) {
            return null;
        }
        return $credentials;
    }

    private function signJwtLocally(array $claims, $privateKey)
    {
        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = $this->base64UrlEncode(json_encode($claims));
        $unsigned = $header . '.' . $payload;
        $key = openssl_pkey_get_private($privateKey);
        if ($key === false || !openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        if (is_resource($key)) openssl_pkey_free($key);
        return $unsigned . '.' . $this->base64UrlEncode($signature);
    }

    private function createFirebaseCustomToken(array $serviceAccount, $uid)
    {
        $now = time();
        return $this->signJwtLocally([
            'iss' => $serviceAccount['client_email'],
            'sub' => $serviceAccount['client_email'],
            'aud' => 'https://identitytoolkit.googleapis.com/google.identity.identitytoolkit.v1.IdentityToolkit',
            'iat' => $now,
            'exp' => $now + 3600,
            'uid' => $uid,
        ], $serviceAccount['private_key']);
    }

    private function requestJson($url, $method, $body = null, array $extraHeaders = [])
    {
        $headers = array_merge(['Accept: application/json'], $extraHeaders);
        if ($body !== null) $headers[] = 'Content-Type: application/json';
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body));
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return [
            'status' => $response === false ? 0 : $status,
            'data' => is_string($response) ? json_decode($response, true) : null,
        ];
    }

    private function base64UrlEncode($value)
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
