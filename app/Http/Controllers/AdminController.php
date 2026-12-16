<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    private function fingerprint(): string
    {
        abort_unless(is_string(config('admin.password')) && strlen(config('admin.password')) >= 16, 503, 'Configurare ADMIN_PASSWORD con almeno 16 caratteri.');

        return hash('sha256', config('admin.password'));
    }

    public function index(Request $request)
    {
        $fingerprint = $this->fingerprint();
        if (! hash_equals($fingerprint, (string) $request->session()->get('admin_key', '')) || $request->session()->get('admin_until', 0) < time()) {
            return response()->view('admin', ['authenticated' => false])->header('Cache-Control', 'no-store, private');
        }
        $filters = $request->validate(['date' => 'nullable|date_format:Y-m-d', 'name' => 'nullable|string|max:24']);
        $date = $filters['date'] ?? now('Europe/Rome')->toDateString();
        $start = CarbonImmutable::parse($date, 'Europe/Rome')->startOfDay()->utc();
        $end = $start->setTimezone('Europe/Rome')->addDay()->utc();
        $during = fn ($query, $column) => $query->where($column, '>=', $start)->where($column, '<', $end);
        $entries = $during(DB::table('participations'), 'joined_at');
        $stats = [
            'Ingressi' => (clone $entries)->count(),
            'Stanze create' => $during(DB::table('room_history'), 'created_at')->count(),
            'Mani avviate' => $during(DB::table('hand_history'), 'started_at')->count(),
            'Attivi negli ultimi 60 secondi' => DB::table('participations')->whereNull('left_at')->where('last_seen_at', '>=', now()->subMinute())->count(),
        ];
        $rows = $entries->join('room_history', 'participations.room_id', '=', 'room_history.room_id')
            ->when($filters['name'] ?? '', fn ($q, $name) => $q->where('name', 'like', '%'.$name.'%'))
            ->select('participations.*', 'room_history.code')->orderByDesc('joined_at')->paginate(50)->withQueryString();

        return response()->view('admin', compact('stats', 'rows', 'date') + ['authenticated' => true])->header('Cache-Control', 'no-store, private');
    }

    public function login(Request $request)
    {
        $this->fingerprint();
        $data = $request->validate(['password' => 'required|string|max:1024']);
        if (! hash_equals(hash('sha256', config('admin.password')), hash('sha256', $data['password']))) {
            return back()->withErrors(['password' => 'Password errata.']);
        }
        $request->session()->regenerate();
        $request->session()->put(['admin_key' => $this->fingerprint(), 'admin_until' => time() + 3600]);

        return redirect('/admin');
    }

    public function logout(Request $request)
    {
        $request->session()->forget(['admin_key', 'admin_until']);
        $request->session()->regenerate();

        return redirect('/admin');
    }
}
