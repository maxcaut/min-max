<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Statistiche admin — Scarta e Vinci</title>
<style>
body{margin:0;background:#101b18;color:#f5f0df;font:16px system-ui,sans-serif}main{max-width:1100px;margin:auto;padding:32px 20px}h1{font-size:28px}a{color:#e6c575}input,button{font:inherit;padding:10px 12px;border-radius:8px;border:1px solid #67746b}input{background:#fff;color:#152019}button{background:#e6c575;color:#17231c;cursor:pointer}form{display:flex;flex-wrap:wrap;gap:12px;align-items:end;margin:24px 0}label{display:grid;gap:6px}.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px}.card{padding:20px;background:#23382e;border-radius:12px}.card strong{display:block;font-size:30px}.scroll{overflow:auto}table{width:100%;border-collapse:collapse;white-space:nowrap}th,td{text-align:left;padding:14px 12px;border-bottom:1px solid #425247}p{line-height:1.6;color:#c7cdbc}.error{color:#ffb5a5}.top{display:flex;justify-content:space-between;align-items:center;gap:16px}.top form{margin:0}
</style>
</head>
<body><main>
<div class="top"><h1>Statistiche admin</h1>@if($authenticated)<form method="post" action="/admin/logout">@csrf<button>Esci</button></form>@endif</div>
@if(!$authenticated)
<p>Accedi per consultare le partecipazioni al gioco. L’accesso dura un’ora.</p>
<form method="post" action="/admin/login">@csrf<label>Password admin<input type="password" name="password" required maxlength="1024" autocomplete="current-password"></label><button>Accedi</button></form>
@else
<p>Le partecipazioni non corrispondono a persone uniche: i nickname sono scelti liberamente. I dati si perdono quando Render azzera SQLite.</p>
<form method="get" action="/admin"><label>Giorno d’ingresso<input type="date" name="date" value="{{ $date }}" required></label><label>Nickname<input name="name" value="{{ request('name') }}" maxlength="24" placeholder="Cerca un nickname"></label><button>Filtra / aggiorna</button></form>
<div class="cards">@foreach($stats as $label => $value)<div class="card"><strong>{{ $value }}</strong>{{ $label }}</div>@endforeach</div>
<p>Totali del giorno selezionato, fuso orario Italia. Il filtro nickname si applica alla tabella. Gli attivi sono riferiti a questo momento; ultima attività aggiornata ogni circa 30 secondi. Le mani per partecipazione sono cumulative, anche su più giorni.</p>
<div class="scroll"><table><thead><tr><th>Nickname</th><th>Stanza</th><th>Ingresso</th><th>Ultima attività</th><th>Uscita</th><th>Mani giocate</th></tr></thead><tbody>
@forelse($rows as $row)
<tr><td>{{ $row->name }}</td><td>{{ $row->code }}</td>@foreach(['joined_at','last_seen_at','left_at'] as $field)<td>{{ $row->$field ? \Carbon\Carbon::parse($row->$field)->timezone('Europe/Rome')->format('d/m/Y H:i:s') : '—' }}</td>@endforeach<td>{{ $row->hands_played }}</td></tr>
@empty<tr><td colspan="6">Nessuna partecipazione per questi filtri.</td></tr>@endforelse
</tbody></table></div>
<p>{{ $rows->total() }} partecipazioni · Pagina {{ $rows->currentPage() }} di {{ $rows->lastPage() }} @if($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">Precedente</a>@endif @if($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}">Successiva</a>@endif</p>
<p>Lo storico delle mani parte dall’installazione del pannello. Gli ingressi già presenti sono recuperati, ma le loro attività precedenti non sono ricostruibili.</p>
@endif
@foreach($errors->all() as $error)<p class="error">{{ $error }}</p>@endforeach
<a href="/">Torna al gioco</a>
</main></body></html>
