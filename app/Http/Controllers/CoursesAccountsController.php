<?php

namespace App\Http\Controllers;

use Auth;
use Illuminate\Http\Request;

/** Read-only admin view of learner and staff accounts in BigByte Courses. */
class CoursesAccountsController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        if (!$user || !$user->hasRole('admin')) {
            abort(403);
        }

        $page = max(1, min(100000, (int) $request->input('page', 1)));
        $search = trim((string) $request->input('search', ''));
        $search = substr($search, 0, 100);
        $coursesUrl = rtrim((string) config('services.courses_sso.base_url'), '/');
        $secret = (string) config('services.courses_sso.secret');
        $accounts = [];
        $pagination = ['current_page' => $page, 'last_page' => 1, 'total' => 0];
        $loadError = null;

        if ($coursesUrl === '' || strlen($secret) < 32) {
            $loadError = 'Courses account access is not configured on the server.';
        } else {
            $url = $coursesUrl . '/api/admin-accounts/?' . http_build_query([
                'page' => $page,
                'search' => $search,
            ]);
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'Authorization: Bearer ' . $secret,
                ],
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $response = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            $data = is_string($response) ? json_decode($response, true) : null;

            if ($status === 200 && is_array($data) && isset($data['accounts']) && is_array($data['accounts'])) {
                $accounts = $data['accounts'];
                if (isset($data['pagination']) && is_array($data['pagination'])) {
                    $pagination = array_merge($pagination, $data['pagination']);
                }
            } else {
                $loadError = 'Could not load Courses accounts. Try again in a moment.';
            }
        }

        return view('bigbyte-app.courses-accounts', compact(
            'accounts', 'pagination', 'search', 'loadError'
        ));
    }
}
