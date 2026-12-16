'use strict';
const $ = id => document.getElementById(id);
let roomCode = location.pathname.match(/^\/stanza\/([A-Z0-9]{6})$/)?.[1] || null;
let current = null, pendingMode = 'create', pendingCode = '', pollTimer, busy = false, renderedState = '';
const nameDialog = $('name-dialog');
function notify(message) { $('toast').textContent = message; $('toast').hidden = false; clearTimeout(notify.timer); notify.timer = setTimeout(() => $('toast').hidden = true, 5000); }
async function api(path, body) {
 const response = await fetch('/api/rooms' + path, { method: body === undefined ? 'GET' : 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }, ...(body === undefined ? {} : {body: JSON.stringify(body)}) });
 let data; try { data = await response.json(); } catch { data = {}; }
 if (!response.ok) { const error = new Error(response.status >= 500 ? 'Il tavolo non risponde. Riprova tra poco.' : response.status === 404 ? 'Stanza non trovata oppure accesso da confermare.' : response.status === 419 ? 'La sessione è scaduta. Ricarica la pagina e riprova.' : response.status === 429 ? 'Troppe richieste: attendi un momento e riprova.' : Object.values(data.errors || {}).flat()[0] || data.message || 'Il tavolo non risponde. Riprova tra poco.'); error.status = response.status; throw error; }
 return data;
}
function openName(mode, code = '') { pendingMode = mode; pendingCode = code; $('name-error').textContent = ''; $('name-submit').textContent = mode === 'create' ? 'Crea il tavolo' : mode === 'match' ? 'Trova giocatori' : 'Prendi posto'; $('name-description').textContent = mode === 'match' ? 'Scegli il nome che vedranno i giocatori al tuo tavolo.' : mode === 'create' ? 'Scegli il nome che vedranno i tuoi amici.' : `Stai per entrare nella stanza ${code}.`; if (!nameDialog.open) nameDialog.showModal(); }
$('match-open').addEventListener('click', () => openName('match'));
$('create-open').addEventListener('click', () => openName('create'));
$('join-form').addEventListener('submit', event => { event.preventDefault(); const code = $('room-code').value.trim().toUpperCase(); if (/^[A-Z0-9]{6}$/.test(code)) openName('join', code); });
$('room-code').addEventListener('input', event => { event.target.value = event.target.value.replace(/[^a-z0-9]/gi, '').toUpperCase(); });
$('name-form').addEventListener('submit', async event => {
 event.preventDefault(); const name = $('player-name').value.trim(); if (!name) { $('name-error').textContent = 'Scrivi il tuo nome per entrare.'; return; }
 $('name-submit').disabled = true; $('name-error').textContent = '';
 try { const result = await api(pendingMode === 'match' ? '/matchmaking' : pendingMode === 'create' ? '' : `/${pendingCode}/join`, { name }); nameDialog.close(); location.assign('/stanza/' + result.code); }
 catch (error) { $('name-error').textContent = error.message; }
 finally { $('name-submit').disabled = false; }
});
$('rules-open').addEventListener('click', () => $('rules-dialog').showModal());
document.querySelectorAll('.close-dialog').forEach(button => button.addEventListener('click', () => button.closest('dialog').close()));
document.querySelector('.close-rules').addEventListener('click', () => $('rules-dialog').close());
nameDialog.addEventListener('close', () => { if (roomCode && !current) { $('home').hidden = false; $('room').hidden = true; $('room-code').value = roomCode; } });
function node(tag, className, text) { const element = document.createElement(tag); if (className) element.className = className; if (text !== undefined) element.textContent = text; return element; }
function card(data, discarded = false) {
 const element = node('div', 'playing-card' + (!data ? ' back' : discarded ? ' discarded' : ''));
 if (!data) { element.setAttribute('aria-label', 'Carta coperta'); const mark = node('span', '', 'min'); mark.append(document.createElement('br'), document.createTextNode('max')); element.append(mark); return element; }
 const rank = ({11:'A',10:'R 10',9:'C 9',8:'F 8'})[data.value] || String(data.value);
 element.setAttribute('aria-label', `${({11:'Asso',10:'Re',9:'Cavallo',8:'Fante'})[data.value] || data.value} di ${data.suit}, valore ${data.value}${discarded ? ', scartata' : ''}`);
 element.append(node('span', 'card-corner', rank), node('span','card-corner corner-bottom',rank));
 const svg = document.createElementNS('http://www.w3.org/2000/svg','svg'); svg.classList.add('suit-large'); svg.setAttribute('aria-hidden','true'); const use = document.createElementNS('http://www.w3.org/2000/svg','use'); use.setAttribute('href', '#' + data.suit); svg.append(use); element.append(svg, node('span','suit-name',data.suit.toUpperCase()));
 if (discarded) element.append(node('span','discard-label','SCARTATA'));
 return element;
}
const chips = value => new Intl.NumberFormat('it-IT').format(value);
let bettingInputKey = '';
let clockOffset = 0;
const seenTimeoutEvents = new Set();
function notifyTimeouts(state) {
 const messages = [];
 for (const event of state.betting.timeout_events || []) {
  const key = `${state.code}:${event.id}`;
  if (seenTimeoutEvents.has(key)) continue;
  seenTimeoutEvents.add(key);
  const player = state.players.find(p => p.id === event.player_id);
  messages.push(event.player_id === state.me
   ? 'Tempo scaduto: hai passato automaticamente.'
   : `${player?.name || 'Un giocatore'} ha passato automaticamente: 30 secondi scaduti.`);
 }
 if (messages.length) notify(messages.join(' '));
}
function updateTurnTimer() {
 const deadline = current?.betting.turn_deadline;
 $('turn-timer').hidden = !deadline || current.status !== 'playing';
 if (deadline) $('turn-timer').textContent = `⏱ ${Math.max(0, Math.ceil(deadline - (Date.now() / 1000 + clockOffset)))} s per la mossa`;
}
setInterval(updateTurnTimer, 250);
function render(state) {
 const fingerprint = JSON.stringify(state);
 if (fingerprint === renderedState) return;
 renderedState = fingerprint; current = state;
 notifyTimeouts(state);
 clockOffset = state.betting.server_time - Date.now() / 1000;
 updateTurnTimer();
 document.body.classList.add('in-room');
 $('room').dataset.status = state.status;
 const matching = state.is_public && state.status === 'waiting';
 const wasMatching = !$('matchmaking').hidden;
 $('home').hidden = true; $('room').hidden = matching; $('matchmaking').hidden = !matching;
 if (matching) {
  $('match-progress').textContent = `${state.players.length} di 3 giocatori al tavolo · ${3 - state.players.length === 1 ? 'manca 1 giocatore' : 'mancano ' + (3 - state.players.length) + ' giocatori'}`;
  if (!wasMatching) $('match-title').focus();
 } else if (wasMatching) notify('Compagnia trovata! La partita è iniziata.');
 $('room-kind').textContent = state.is_public ? 'IL VOSTRO TAVOLO PUBBLICO' : 'LA VOSTRA STANZA PRIVATA';
 document.querySelector('.invite-bar').hidden = state.is_public;

 $('invite-code').textContent = state.code; $('player-count').textContent = `${state.players.length} / 8`;
 const me = state.players.find(p => p.id === state.me);
 const waiting = state.status === 'waiting', finished = state.status === 'finished';
 const betting = state.betting, actor = state.players.find(p => p.id === betting.actor);
 const funded = state.players.filter(p => p.chips > 0).length;
 $('reveal-count').textContent = `${state.revealed} / 4 carte scoperte`;
 $('table-phase').textContent = waiting ? 'LA SERATA STA PER INIZIARE' : finished ? 'LE CARTE HANNO PARLATO' : betting.phase === 'declaration' ? 'SCEGLI MINIMA O MASSIMA' : betting.phase === 'betting' ? 'È IL MOMENTO DI PUNTARE' : 'UNA CARTA ALLA VOLTA';
 $('pot-amount').textContent = chips(betting.pot);
 $('pot-label').textContent = finished ? 'Piatto assegnato' : 'Piatto della mano';
 $('hand-number').textContent = `Mano ${Math.max(1,state.hand_number)}`;
 $('board-cards').replaceChildren(...Array.from({length:4}, (_,i) => card(state.board[i])));
 $('hand-cards').replaceChildren(...(me.hand?.length ? me.hand : waiting ? [null,null,null] : []).map(c => card(c, c && state.board.some(b => b.value === c.value))));
 $('my-total').textContent = waiting || me.total === null ? '—' : me.total;
 $('hand-note').textContent = waiting ? 'Le carte arriveranno quando la partita inizierà.' : !me.in_hand ? 'Sei spettatore: non avevi fiches per questa mano.' : me.folded ? 'Hai passato: le tue fiches nel piatto restano in gioco, ma non puoi vincerlo.' : 'Totale = somma delle sole carte non scartate nella tua mano.';
 $('table-message').textContent = waiting ? (funded < 3 ? 'Servono almeno 3 giocatori con fiches per iniziare.' : me.host ? 'La compagnia è pronta? Quota di 10 fiches a testa.' : 'Aspettiamo che il capotavolo distribuisca le carte.') : finished ? (betting.uncontested ? 'Tutti hanno passato. Il piatto va a chi è rimasto.' : 'Mano conclusa. Le fiches sono state assegnate.') : betting.phase === 'declaration' ? (betting.can_declare ? 'Dichiara: minima o massima.' : 'Aspettiamo le dichiarazioni dei giocatori in gioco.') : betting.phase === 'betting' ? (betting.my_turn ? 'Tocca a te: scegli la mossa.' : `Aspettiamo la puntata di ${actor?.name || 'un giocatore'}.`) : 'Puntate chiuse. La prossima carta si scopre automaticamente.';
 const action = $('game-action');
 action.hidden = !me.host || (!waiting && !finished);
 action.disabled = busy || (waiting && funded < 3);
 action.textContent = waiting ? 'Distribuisci · quota 10' : finished ? 'Un’altra mano' : `Scopri la ${['prima','seconda','terza','quarta'][state.revealed]} carta`;
 $('leave-button').hidden = !waiting;
 $('players-list').replaceChildren(...state.players.map(p => {
  const row = node('div',`player-row${p.id === betting.actor ? ' is-actor' : ''}${p.folded ? ' is-folded' : ''}`);
  row.append(node('span','avatar',Array.from(p.name)[0].toLocaleUpperCase()));
  const label = node('div','player-name',p.name + (p.id === state.me ? ' (tu)' : ''));
  if (p.id === betting.dealer) { const dealer = node('span','dealer-label','D'); dealer.title = 'Mazziere'; label.append(dealer); }
  const status = waiting ? (p.chips === 0 ? 'SENZA FICHES' : p.host ? 'CAPOTAVOLO' : 'AL TAVOLO') : !p.in_hand ? 'SPETTATORE' : p.folded ? 'HA PASSATO' : p.all_in ? 'ALL-IN' : p.id === betting.actor ? 'STA PUNTANDO' : `${p.count} carte · ${chips(p.round_bet)} nel giro`;
  label.append(node('small','',status));
  const declaration = betting.declarations?.[p.id];
  if (declaration) label.append(node('small','',declaration === 'min' ? 'MINIMA' : 'MASSIMA'));
  const choice = betting.player_actions?.[p.id];
  if (!waiting && choice) {
   const names = {check:'Check',call:'Chiama',raise:'Punta / rilancia',fold:'Passa',all_in:'All-in'};
   label.append(node('small','last-choice',`Ultima scelta: ${names[choice.action]}${choice.amount ? ' · ' + chips(choice.amount) + ' fiches' : ''}`));
  }
  row.append(label);
  const balance = node('div','player-chips',chips(p.chips)); balance.append(node('small','','fiches')); row.append(balance); return row;
 }));
 const list = $('players-list'), actorRow = list.querySelector('.is-actor');
 if (actorRow && list.scrollWidth > list.clientWidth) {
  const listBounds = list.getBoundingClientRect(), actorBounds = actorRow.getBoundingClientRect();
  list.scrollLeft += actorBounds.left + actorBounds.width / 2 - listBounds.left - list.clientLeft - list.clientWidth / 2;
 }
 renderBetting(state,me);
 renderResults(state);
}
function renderBetting(state, me) {
 const betting = state.betting;
 $('my-chips').textContent = chips(me.chips); $('my-committed').textContent = chips(me.committed); $('my-call').textContent = state.status === 'playing' && me.in_hand && !me.folded ? chips(Math.min(me.chips,betting.to_call)) : '0';
 $('declaration-controls').hidden = !betting.can_declare;
 $('declare-min').disabled = $('declare-max').disabled = busy;
 $('betting-controls').hidden = !betting.my_turn;
 $('betting-wait').hidden = state.status !== 'playing' || betting.my_turn || betting.can_declare;
 const actor = state.players.find(p => p.id === betting.actor);
 $('betting-wait').textContent = me.folded ? 'Hai passato. Puoi seguire il resto della mano.' : !me.in_hand ? 'Segui la mano da spettatore.' : betting.phase === 'declaration' ? 'Aspettiamo le dichiarazioni dei giocatori ancora in gioco.' : me.all_in ? 'Sei all-in. Resti in gioco per i piatti a cui hai contribuito.' : betting.phase === 'reveal' ? 'Giro concluso. Attendiamo la prossima carta.' : `Turno di ${actor?.name || 'un giocatore'}.`;
 $('betting-round-label').textContent = state.revealed === 4 ? 'Puntata finale · minima / massima' : `Giro ${state.revealed + 1} di 5`;
 const due = Math.min(me.chips,betting.to_call);
 $('betting-hint').textContent = betting.to_call ? `Per restare devi aggiungere ${chips(due)} fiches${due === me.chips ? ' (all-in)' : ''}.` : 'Puoi fare check o aprire una puntata.';
 $('check-call').textContent = betting.to_call ? `Chiama ${chips(due)}${due === me.chips ? ' · all-in' : ''}` : 'Check';
 $('check-call').disabled = busy || !betting.my_turn;
 $('fold-button').disabled = busy || !betting.my_turn;
 $('all-in-button').textContent = `All-in · ${chips(me.chips)}`;
 $('all-in-button').disabled = busy || !betting.can_all_in;
 const fullRaise = betting.can_raise && betting.max_raise_to >= betting.min_raise_to;
 $('raise-form').hidden = !fullRaise;
 $('raise-submit').disabled = busy || !fullRaise;
 $('raise-label').textContent = `${betting.current_bet ? 'Rilancia' : 'Punta'} · totale nel giro`;
 $('raise-submit').textContent = betting.current_bet ? 'Rilancia' : 'Punta';
 $('raise-amount').min = betting.min_raise_to; $('raise-amount').max = betting.max_raise_to;
 $('raise-amount').disabled = busy || !fullRaise;
 const key = `${state.revision}:${betting.actor}`;
 if (key !== bettingInputKey) { $('raise-amount').value = betting.min_raise_to; bettingInputKey = key; }
 $('raise-limit').textContent = `Minimo ${chips(betting.min_raise_to)} · massimo ${chips(betting.max_raise_to)}. Il totale include le fiches già puntate in questo giro.`;
}
function renderResults(state) {
 const results = $('results');
 const showdownKey = `${state.code}:${state.hand_number}`;
 const previousShowdown = results.querySelector('details');
 const showdownOpen = previousShowdown?.dataset.hand === showdownKey && previousShowdown.open;
 results.replaceChildren();
 if (state.status !== 'finished') return;
 const labels = {min:'Minimo',max:'Massimo',bingo:'Bingo',uncontested:'Ultimo in gioco',sole_eligible:'Unico avente diritto'};
 state.betting.pots.forEach((pot,i) => {
  const block = node('div','result-line pot-result');
  block.append(node('h3','',`${i === 0 ? 'Piatto principale' : `Piatto separato ${i}`} · ${chips(pot.amount)} fiches`));
  for (const kind of Object.keys(labels)) {
   const awards = pot.awards.filter(a => a.kind === kind);
   if (awards.length) { const line = node('p'); line.append(node('strong','',labels[kind] + ': '),document.createTextNode(awards.map(a => `${state.players.find(p => p.id === a.player_id)?.name || 'Giocatore'} +${chips(a.amount)}`).join(' / '))); block.append(line); }
  }
  if (i > 0) block.append(node('p','payout-note','Riservato a: ' + pot.eligible.map(id => state.players.find(p => p.id === id)?.name).join(', ')));
  results.append(block);
 });
 if (state.betting.refunds.length) { const refunds = node('div','result-line'); refunds.textContent = 'Restituite le fiches non chiamate: ' + state.betting.refunds.map(r => `${state.players.find(p => p.id === r.player_id)?.name} +${chips(r.amount)}`).join(' / '); results.append(refunds); }
 if (state.revealed === 4) {
  const details = node('details','result-line'); details.append(node('summary','','Mostra le mani allo showdown'));
  details.dataset.hand = showdownKey;
  details.open = Boolean(showdownOpen);
  state.players.filter(p => p.in_hand && !p.folded && p.hand).forEach(p => {
   const group = node('div'); group.append(node('strong','',`${p.name} · totale ${p.total}`));
   const hand = node('div','hand-cards'); hand.append(...p.hand.map(c => card(c,state.board.some(b => b.value === c.value)))); group.append(hand); details.append(group);
  });
  results.append(details);
 }
}
async function sendDeclaration(choice) {
 if (busy || !current?.betting.can_declare) return;
 busy = true; renderBetting(current,current.players.find(p => p.id === current.me));
 try { await api(`/${roomCode}/declare`,{choice}); await poll(); }
 catch(error) { notify(error.message); await poll(); }
 finally { busy = false; renderedState = ''; if(current) render(current); }
}
$('declare-min').addEventListener('click', () => sendDeclaration('min'));
$('declare-max').addEventListener('click', () => sendDeclaration('max'));
async function sendBet(action, amount = null) {
 if (busy || !current?.betting.my_turn) return;
 const revision = current.revision;
 busy = true; renderBetting(current,current.players.find(p => p.id === current.me));
 try { await api(`/${roomCode}/bet`,{action,amount,expected_revision:revision}); await poll(); }
 catch(error) { notify(error.message); await poll(); }
 finally { busy = false; renderedState = ''; if(current) render(current); }
}
$('check-call').addEventListener('click', () => sendBet(current.betting.to_call ? 'call' : 'check'));
$('fold-button').addEventListener('click', () => sendBet('fold'));
$('all-in-button').addEventListener('click', () => sendBet('all_in'));
$('raise-form').addEventListener('submit', event => { event.preventDefault(); sendBet('raise',Number($('raise-amount').value)); });
async function poll(initial = false) {
 clearTimeout(pollTimer); if (!roomCode) return;
 try { const state = await api('/' + roomCode); render(state); $('connection-status').textContent = 'Tavolo sincronizzato'; document.body.dataset.connection = 'online'; $('match-connection').textContent = 'Puoi tenere aperta questa pagina mentre aspetti.'; }
 catch(error) { if (error.status === 404 && current?.is_public) { notify('La ricerca è terminata. Entra di nuovo in coda.'); location.assign('/'); return; } if (initial && error.status === 404) { openName('join', roomCode); return; } $('connection-status').textContent = 'Connessione interrotta · riprovo…'; $('match-connection').textContent = 'Connessione interrotta: riproviamo a collegarci alla coda…'; document.body.dataset.connection = 'offline'; if (initial) notify(error.message); }
 pollTimer = setTimeout(() => poll(), document.hidden ? 12000 : 2500);
}
$('game-action').addEventListener('click', async () => {
 if (busy || !current) return; busy = true; $('game-action').disabled = true;
 try { await api(`/${roomCode}/action`, {action:current.status === 'waiting' ? 'start' : current.status === 'finished' ? 'reset' : 'reset'}); await poll(); }
 catch(error) { notify(error.message); }
 finally { busy = false; renderedState = ''; if(current) render(current); }
});
async function leaveRoom() { if(busy) return; busy=true; try { await api(`/${roomCode}/leave`,{}); location.assign('/'); } catch(error) { notify(error.message); } finally { busy=false; } }
$('leave-button').addEventListener('click', leaveRoom);
$('match-cancel').addEventListener('click', leaveRoom);
async function copy(text) { try { await navigator.clipboard.writeText(text); notify('Copiato! Condividilo con i tuoi amici.'); } catch { notify('Codice stanza: ' + roomCode); } }
$('copy-code').addEventListener('click', () => copy(roomCode));
$('share-room').addEventListener('click', async () => { const url=location.origin+'/stanza/'+roomCode; if(navigator.share) { try { await navigator.share({title:'Una mano a Scarta e Vinci M&m?',text:`Entra nella mia stanza con il codice ${roomCode}`,url}); } catch(error) { if(error.name!=='AbortError') await copy(url); } } else await copy(url); });
document.addEventListener('visibilitychange', () => { if(!document.hidden && roomCode && current) poll(); });
if(roomCode) { document.body.classList.add('in-room'); $('home').hidden=true; $('room').hidden=false; poll(true); }
