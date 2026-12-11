@extends('layouts.app')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
    <style>
        .activity-log-page { display: flex; flex-direction: column; gap: 18px; }
        .activity-log-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; }
        .activity-log-stat { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px 18px; }
        .activity-log-stat-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: #64748b; }
        .activity-log-stat-value { font-size: 24px; font-weight: 800; color: #0f172a; margin-top: 4px; font-variant-numeric: tabular-nums; }
        .activity-log-filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; align-items: end; }
        .activity-log-filters label { display: block; font-size: 11px; font-weight: 700; color: #475569; margin-bottom: 4px; text-transform: uppercase; }
        .activity-log-badge { display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 9999px; font-size: 11px; font-weight: 600; white-space: nowrap; }
        .activity-log-badge--module { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
        .activity-log-badge--active { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
        .activity-log-badge--undone { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
        .activity-log-badge--readonly { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
        .activity-log-pre { margin: 0; padding: 10px 12px; background: #0f172a; color: #e2e8f0; border-radius: 8px; font-size: 11.5px; overflow-x: auto; max-height: 260px; white-space: pre-wrap; word-break: break-word; }
    </style>
@endpush

@section('content')
<div class="activity-log-page">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
        <div>
            <h1 style="margin:0;font-size:22px;font-weight:800;color:#0f172a;">User Activity Logs</h1>
        </div>
    </div>

    <div class="activity-log-stats">
        <div class="activity-log-stat">
            <div class="activity-log-stat-label">Total Logged Actions</div>
            <div class="activity-log-stat-value">{{ number_format($stats['total']) }}</div>
        </div>
        <div class="activity-log-stat">
            <div class="activity-log-stat-label">Ready to Undo</div>
            <div class="activity-log-stat-value" style="color:#1d4ed8;">{{ number_format($stats['undoable']) }}</div>
        </div>
        <div class="activity-log-stat">
            <div class="activity-log-stat-label">Already Undone</div>
            <div class="activity-log-stat-value" style="color:#b45309;">{{ number_format($stats['undone']) }}</div>
        </div>
    </div>

    <div class="table-card" style="padding:16px;">
        <form method="GET" action="{{ route('admin.activity-logs.index') }}" class="activity-log-filters">
            <div style="grid-column: span 2; min-width: 220px;">
                <label for="logSearch">Search</label>
                <input type="text" id="logSearch" name="search" value="{{ $search }}" class="form-control form-control-sm" placeholder="User, CS no, series code, action, description...">
            </div>
            <div>
                <label for="logModule">Module</label>
                <select id="logModule" name="module" class="form-control form-control-sm">
                    <option value="">All modules</option>
                    @foreach($modules as $mod)
                        <option value="{{ $mod }}" @selected($module === $mod)>{{ $mod }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="logRole">Role</label>
                <select id="logRole" name="role" class="form-control form-control-sm">
                    <option value="">All roles</option>
                    @foreach($roles as $r)
                        <option value="{{ $r }}" @selected($role === $r)>{{ $r }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="logUser">User</label>
                <select id="logUser" name="user_id" class="form-control form-control-sm">
                    <option value="">All users</option>
                    @foreach($users as $u)
                        <option value="{{ $u->id }}" @selected($userId === $u->id)>{{ $u->name }} ({{ $u->role }})</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="logStatus">State</label>
                <select id="logStatus" name="status" class="form-control form-control-sm">
                    <option value="all" @selected($status === 'all')>All</option>
                    <option value="undoable" @selected($status === 'undoable')>Undoable only</option>
                    <option value="active" @selected($status === 'active')>Active (not undone)</option>
                    <option value="undone" @selected($status === 'undone')>Undone</option>
                </select>
            </div>
            <div>
                <label for="logDateFrom">From date</label>
                <input type="date" id="logDateFrom" name="date_from" value="{{ $dateFrom }}" class="form-control form-control-sm">
            </div>
            <div>
                <label for="logDateTo">To date</label>
                <input type="date" id="logDateTo" name="date_to" value="{{ $dateTo }}" class="form-control form-control-sm">
            </div>
            <div style="display:flex;gap:8px;">
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a href="{{ route('admin.activity-logs.index') }}" class="btn btn-secondary btn-sm">Reset</a>
            </div>
        </form>
    </div>

    <div class="table-card" style="padding:0;overflow:hidden;">
        <div class="table-responsive">
            <table class="gls-table" style="width:100%;margin:0;">
                <thead>
                    <tr>
                        <th style="width:155px;">Date &amp; Time (PHT)</th>
                        <th style="width:170px;">User</th>
                        <th style="width:110px;">Module</th>
                        <th>Action &amp; Description</th>
                        <th style="width:140px;">Subject</th>
                        <th style="width:120px;">Status</th>
                        <th style="width:160px;text-align:right;">Controls</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                        @php
                            $timestamp = $log->created_at?->timezone('Asia/Manila')->format('M d, Y, g:i:s A') ?? '—';
                            $detailPayload = [
                                'id' => $log->id,
                                'timestamp' => $timestamp.' PHT',
                                'user' => $log->user_name.($log->user_role ? ' ('.$log->user_role.')' : ''),
                                'module' => $log->module,
                                'action' => $log->action,
                                'description' => $log->description,
                                'subject' => $log->subject_label ?: '—',
                                'method' => $log->method ?: '—',
                                'route' => $log->route_name ?: '—',
                                'ip' => $log->ip_address ?: '—',
                                'before' => $log->before_state,
                                'after' => $log->after_state,
                                'undone_at' => $log->undone_at?->timezone('Asia/Manila')->format('M d, Y, g:i:s A'),
                                'undone_by' => $log->undone_by_name,
                                'undo_notes' => $log->undo_notes,
                            ];
                        @endphp
                        <tr>
                            <td style="font-size:12px;white-space:nowrap;">{{ $timestamp }}</td>
                            <td>
                                <div style="font-weight:700;font-size:12.5px;color:#0f172a;">{{ $log->user_name }}</div>
                                @if($log->user_role)
                                    <div style="font-size:11px;color:#64748b;">{{ $log->user_role }}</div>
                                @endif
                            </td>
                            <td><span class="activity-log-badge activity-log-badge--module">{{ $log->module }}</span></td>
                            <td>
                                <div style="font-weight:600;font-size:12.5px;color:#0f172a;">{{ $log->description }}</div>
                                <div style="font-size:11px;color:#64748b;font-family:monospace;">{{ $log->action }}@if($log->ip_address) · {{ $log->ip_address }}@endif</div>
                            </td>
                            <td style="font-family:monospace;font-size:12px;">{{ $log->subject_label ?: '—' }}</td>
                            <td>
                                @if($log->undone_at)
                                    <span class="activity-log-badge activity-log-badge--undone" title="Undone by {{ $log->undone_by_name }} on {{ $log->undone_at->timezone('Asia/Manila')->format('M d, Y g:i A') }} PHT">Undone</span>
                                @elseif($log->canBeUndone())
                                    <span class="activity-log-badge activity-log-badge--active">Undoable</span>
                                @else
                                    <span class="activity-log-badge activity-log-badge--readonly">Logged</span>
                                @endif
                            </td>
                            <td style="text-align:right;white-space:nowrap;">
                                <div style="display:inline-flex;gap:6px;align-items:center;justify-content:flex-end;">
                                    <button type="button" class="btn btn-secondary btn-sm"
                                        data-activity-detail="{{ json_encode($detailPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) }}">
                                        Details
                                    </button>
                                    @if($log->canBeUndone())
                                        <form method="POST" action="{{ route('admin.activity-logs.undo', $log) }}" style="margin:0;"
                                            data-confirm-password
                                            data-confirm="Undo action #{{ $log->id }} ({{ $log->description }})? This reverts the recorded change."
                                            data-confirm-title="Undo User Action"
                                            data-confirm-accept="Confirm Undo"
                                            data-confirm-tone="danger">
                                            @csrf
                                            <button type="submit" class="btn btn-secondary btn-sm" style="color:#dc2626;border-color:#fca5a5;">Undo</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" style="text-align:center;padding:36px;color:#64748b;">No activity logs matched the current filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($logs->hasPages())
            <div style="padding:12px 16px;border-top:1px solid #e2e8f0;">
                {{ $logs->links('pagination.gls') }}
            </div>
        @endif
    </div>
</div>

<dialog id="activity-log-detail-modal" class="accepted-document-mismatch-modal" style="width:min(720px, calc(100vw - 32px));" aria-labelledby="activity-log-detail-title">
    <div class="accepted-document-mismatch-header">
        <div>
            <h2 id="activity-log-detail-title" data-activity-modal-title>Action Details</h2>
            <p class="accepted-document-mismatch-description" data-activity-modal-subtitle></p>
        </div>
        <button type="button" class="accepted-document-mismatch-close" data-activity-modal-close aria-label="Close details">&times;</button>
    </div>
    <div class="accepted-document-mismatch-body" data-activity-modal-body></div>
    <div class="accepted-document-mismatch-footer">
        <button type="button" class="btn btn-primary" data-activity-modal-close>Close</button>
    </div>
</dialog>

@push('scripts')
<script>
(() => {
    const dialog = document.getElementById('activity-log-detail-modal');
    if (!dialog) return;
    const titleEl = dialog.querySelector('[data-activity-modal-title]');
    const subtitleEl = dialog.querySelector('[data-activity-modal-subtitle]');
    const bodyEl = dialog.querySelector('[data-activity-modal-body]');
    dialog.querySelectorAll('[data-activity-modal-close]').forEach(btn => btn.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close(); });

    document.addEventListener('click', (event) => {
        const trigger = event.target instanceof Element ? event.target.closest('[data-activity-detail]') : null;
        if (!trigger) return;
        let data = null;
        try { data = JSON.parse(trigger.getAttribute('data-activity-detail') || 'null'); } catch { return; }
        if (!data) return;

        titleEl.textContent = `Log #${data.id} · ${data.module} · ${data.action}`;
        subtitleEl.textContent = `${data.timestamp} · ${data.user} · IP: ${data.ip}`;

        const nodes = [];
        const addCard = (heading, content, isPre = false) => {
            const sec = document.createElement('section');
            sec.className = 'accepted-document-mismatch-card';
            const h = document.createElement('h3');
            h.textContent = heading;
            sec.appendChild(h);
            if (isPre) {
                const pre = document.createElement('pre');
                pre.className = 'activity-log-pre';
                pre.textContent = JSON.stringify(content, null, 2);
                sec.appendChild(pre);
            } else {
                const p = document.createElement('p');
                p.style.margin = '0';
                p.style.fontSize = '13px';
                p.textContent = content;
                sec.appendChild(p);
            }
            nodes.push(sec);
        };

        addCard('Summary', `${data.description} (Subject: ${data.subject}, Route: ${data.method} ${data.route})`);
        if (data.undone_at) {
            addCard('Undo Record', `Undone on ${data.undone_at} PHT by ${data.undone_by || 'IT Admin'}${data.undo_notes ? ` — Notes: ${data.undo_notes}` : ''}`);
        }
        if (data.before !== null && data.before !== undefined) {
            addCard('Previous State (Before)', data.before, true);
        }
        if (data.after !== null && data.after !== undefined) {
            addCard('Updated State (After)', data.after, true);
        }
        bodyEl.replaceChildren(...nodes);
        dialog.showModal();
    });
})();
</script>
@endpush
@endsection
