@php
    $list = $data['list'] ?? null;
    $tone = ['issued' => 'is-ok', 'accepted' => 'is-ok', 'delivered' => 'is-ok', 'reported' => 'is-ok', 'rejected' => 'is-bad', 'failed' => 'is-bad', 'cancelled' => 'is-bad', 'unknown' => 'is-warn', 'pending' => 'is-warn'];
    $deadlineTone = ['warned' => 'is-warn', 'overdue' => 'is-bad', 'fulfilled' => 'is-ok'];
    $observed = static fn (mixed $value): string => $value === null ? $ui->t('ui_observed_empty') : (is_array($value) ? $ui->money($value['amount_minor'], $value['currency']) : (string) $value);
@endphp
@if(!($data['installed'] ?? false))
    <p class="af-muted">{{ $ui->t('ui_documents_none') }}</p>
@else
    <form class="af-filters" method="get" action="{{ $ui->moduleUrl }}">
        <input type="hidden" name="tab" value="documents">
        <label>{{ $ui->t('ui_order') }}<input type="text" name="order" value="{{ $filters['order'] ?? '' }}"></label>
        <label>{{ $ui->t('ui_document_number') }}<input type="text" name="number" value="{{ $filters['number'] ?? '' }}"></label>
        <label>{{ $ui->t('ui_document_deadlines') }}
            <select name="deadline"><option value="">{{ $ui->t('ui_all') }}</option>
                @foreach(['approaching', 'overdue'] as $filter)<option value="{{ $filter }}" @selected(($filters['deadline'] ?? '') === $filter)>{{ $ui->t('ui_deadline_filter_' . $filter) }}</option>@endforeach
            </select>
        </label>
        <label><input type="checkbox" name="changed" value="1" @checked(($filters['changed'] ?? '') !== '')> {{ $ui->t('ui_documents_changed') }}</label>
        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_filter') }}</button>
        <a href="{{ $ui->url(['tab' => 'documents']) }}">{{ $ui->t('ui_reset') }}</a>
    </form>
    <p class="af-note">{{ $ui->t('ui_documents_intro') }}@if(!$list['can_download']) {{ $ui->t('ui_documents_personal') }}@endif</p>
    @if($list['deadlines']['overdue'] > 0 || $list['deadlines']['approaching'] > 0)
        <p>
            @if($list['deadlines']['overdue'] > 0)<a class="af-badge is-bad" href="{{ $ui->url(['tab' => 'documents', 'deadline' => 'overdue']) }}">{{ $ui->t('ui_deadlines_overdue', ['n' => $list['deadlines']['overdue']]) }}</a>@endif
            @if($list['deadlines']['approaching'] > 0)<a class="af-badge is-warn" href="{{ $ui->url(['tab' => 'documents', 'deadline' => 'approaching']) }}">{{ $ui->t('ui_deadlines_approaching', ['n' => $list['deadlines']['approaching']]) }}</a>@endif
        </p>
    @endif
    <p class="af-small af-muted">{{ $ui->t('ui_deadlines_note') }}</p>

    <p class="af-muted">{{ $ui->t('ui_found', ['n' => $list['total']]) }}</p>
    @foreach($list['documents'] as $d)
        <section class="af-card" style="margin-bottom:.75rem">
            <h3>
                {{ $d['kind'] }} @if($d['number'] !== null)<code>{{ $d['number'] }}</code>@endif
                @if($d['totals']) · {{ $ui->money($d['totals']['total']['amount_minor'], $d['totals']['total']['currency']) }}@endif
                @foreach($d['statuses'] as $dimension => $status)
                    @if($status !== null)<span class="af-badge {{ $tone[$status] ?? '' }}" title="{{ $ui->t('ui_document_dimension_' . $dimension) }}">{{ $ui->t('ui_document_dimension_' . $dimension) }}: {{ $status }}</span>@endif
                @endforeach
                @foreach($d['observations'] as $o)
                    @if($o['standing'])<span class="af-badge is-warn">{{ $ui->t('ui_observed_' . $o['kind']) }}</span>@endif
                @endforeach
            </h3>
            <p class="af-small af-muted">
                {{ $d['provider'] }} · <span class="af-badge {{ $d['environment'] === 'live' ? 'is-ok' : '' }}">{{ $d['environment'] }}</span> · {{ $d['format'] }}
                @if($d['jurisdiction']) · {{ $d['jurisdiction'] }}@endif
                @if($d['issuer_id']) · {{ $ui->t('ui_document_issuer') }} <code>{{ $d['issuer_id'] }}</code>@endif
                @if($d['dates'] && $d['dates']['issue']) · {{ $ui->t('ui_document_issued') }} {{ $d['dates']['issue'] }} ({{ $d['dates']['time_zone'] }})@endif
                · {{ $ui->t('ui_document_retain_until') }} {{ $d['retain_until'] ?? $ui->t('ui_document_retain_open') }}
            </p>
            @if($d['restricted'])<p class="af-small af-muted">{{ $ui->t('ui_document_restricted') }}</p>@endif
            @if(($d['recipient'] ?? null) !== null)
                <p class="af-small">{{ $ui->t('ui_document_recipient') }}: {{ $d['recipient']['name'] }}
                    @foreach(['company_id', 'tax_id', 'vat_id'] as $key)@if($d['recipient'][$key]) · {{ $key }} <code>{{ $d['recipient'][$key] }}</code>@endif @endforeach
                    @if($d['recipient']['peppol_id']) · Peppol <code>{{ $d['recipient']['peppol_scheme'] }}:{{ $d['recipient']['peppol_id'] }}</code>@endif
                    @foreach($d['checks'] ?? [] as $kind => $check) · {{ $kind }}: <span class="af-badge {{ in_array($check['outcome'], ['found', 'valid'], true) ? 'is-ok' : 'is-warn' }}">{{ $check['outcome'] }}</span> ({{ $check['source'] }}, {{ $ui->time($check['at']) }})@endforeach
                </p>
            @endif
            @if($d['totals'] && ($d['totals']['vat'] ?? null))
                <p class="af-small">{{ $ui->t('ui_document_vat') }} {{ $ui->money($d['totals']['vat']['amount_minor'], $d['totals']['vat']['currency']) }}
                    @foreach($d['totals']['vat_breakdown'] as $line) · {{ $line['rate'] }} %: {{ $ui->money($line['vat_minor'], $d['totals']['total']['currency']) }}@endforeach
                </p>
            @endif
            @if($d['totals'] && (($d['totals']['gross'] ?? null) || ($d['totals']['withheld'] ?? null)))
                <p class="af-small">
                    @if($d['totals']['gross'] ?? null){{ $ui->t('ui_document_gross') }} {{ $ui->money($d['totals']['gross']['amount_minor'], $d['totals']['gross']['currency']) }} · @endif
                    @if($d['totals']['withheld'] ?? null){{ $ui->t('ui_document_withheld') }} {{ $ui->money($d['totals']['withheld']['amount_minor'], $d['totals']['withheld']['currency']) }} · @endif
                    {{ $ui->t('ui_document_payable') }} {{ $ui->money($d['totals']['total']['amount_minor'], $d['totals']['total']['currency']) }}
                </p>
            @endif
            @if(($d['totals']['tax_components'] ?? []) !== [])
                <table class="af-table">
                    <thead><tr><th>{{ $ui->t('ui_tax') }}</th><th>{{ $ui->t('ui_tax_jurisdiction') }}</th><th>{{ $ui->t('ui_tax_basis') }}</th><th>{{ $ui->t('ui_tax_rate') }}</th><th>{{ $ui->t('ui_tax_amount') }}</th><th>{{ $ui->t('ui_tax_exemption') }}</th></tr></thead>
                    <tbody>
                    @foreach($d['totals']['tax_components'] as $tax)
                        <tr>
                            <td>{{ $ui->t('ui_tax_category_' . $tax['category']) }}@if($tax['source_code'] !== null) <code>{{ $tax['source_code'] }}</code>@endif
                                @if($tax['direction'] !== 'added' && $tax['category'] !== 'withholding') · {{ $ui->t('ui_tax_direction_' . $tax['direction']) }}@endif</td>
                            <td>{{ $tax['jurisdiction'] ?? $ui->t('ui_tax_unknown') }}</td>
                            <td>{{ $tax['basis'] === null ? $ui->t('ui_tax_unknown') : $ui->money($tax['basis']['amount_minor'], $tax['basis']['currency']) }}</td>
                            <td>{{ $tax['rate'] === null ? $ui->t('ui_tax_unknown') : ($tax['rate'] === 'none' ? $ui->t('ui_tax_no_rate') : $tax['rate'] . ' %') }}</td>
                            <td>{{ $tax['amount'] === null ? $ui->t('ui_tax_unknown') : $ui->money($tax['amount']['amount_minor'], $tax['amount']['currency']) }}</td>
                            <td>{{ implode(' · ', array_filter([$tax['exemption']['code'] ?? null, $tax['exemption']['reason'] ?? null, $tax['exemption']['evidence'] ?? null])) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
            @if(($d['service_periods'] ?? []) !== [])
                <table class="af-table">
                    <thead><tr><th>{{ $ui->t('ui_service_period') }}</th><th>{{ $ui->t('ui_service_start') }}</th><th>{{ $ui->t('ui_service_end') }}</th><th>{{ $ui->t('ui_service_amount') }}</th><th>{{ $ui->t('ui_service_changes') }}</th></tr></thead>
                    <tbody>
                    @foreach($d['service_periods'] as $period)
                        <tr>
                            <td>{{ $ui->t('ui_service_kind_' . $period['kind']) }}@if($period['reason'] !== null) ({{ $ui->t('ui_service_reason_' . $period['reason']) }})@endif <code>{{ $period['source'] }}:{{ $period['id'] }}</code></td>
                            <td>{{ $period['start'] ?? $ui->t('ui_service_unknown') }}</td>
                            <td>@if($period['end'] === 'open'){{ $ui->t('ui_service_open') }}@else{{ $period['end'] ?? $ui->t('ui_service_unknown') }}@if($period['end'] !== null) ({{ $ui->t($period['end_included'] === null ? 'ui_service_end_unclear' : ($period['end_included'] ? 'ui_service_end_included' : 'ui_service_end_excluded')) }})@endif @endif
                                <span class="af-muted">{{ $period['time_zone'] ?? $ui->t('ui_service_zone_unknown') }}</span></td>
                            <td>{{ $period['amount'] === null ? $ui->t('ui_service_unknown') : $ui->money($period['amount']['amount_minor'], $period['amount']['currency']) }}</td>
                            <td>@if($period['original'] !== null)<code>{{ $period['original'] }}</code>@elseif(in_array($period['kind'], ['ended', 'credit'], true)){{ $ui->t('ui_service_unknown') }}@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
            <p class="af-small">{{ $ui->t('ui_document_links') }}:
                @foreach($d['orders'] as $o) {{ $ui->t('ui_order') }} <a href="{{ $ui->url(['tab' => 'payments', 'order' => $o['id']]) }}">{{ $o['id'] }}</a>@endforeach
                @foreach($d['payments'] as $p) · {{ $p['relation'] }} <code class="af-small">{{ $p['id'] }}</code>@endforeach
                @foreach($d['documents'] as $p) · {{ $p['relation'] }} <code class="af-small">{{ $p['id'] }}</code>@endforeach
                @foreach($d['followed_by'] as $p) · {{ $ui->t('ui_document_followed_' . $p['relation']) }} {{ $p['kind'] }} <code>{{ $p['number'] ?? $p['id'] }}</code> ({{ $p['lifecycle'] }})@endforeach
                @if($d['identifiers'] !== []) · {{ $ui->t('ui_document_identifiers') }}: @foreach($d['identifiers'] as $key => $value){{ $key }} <code>{{ $value }}</code> @endforeach @endif
            </p>
            @if(($d['links'] ?? []) !== [])<p class="af-small">{{ $ui->t('ui_document_open_in') }}: @include('aFina::manager.partials.links', ['links' => $d['links']])</p>@endif
            @if(($d['buyer_link'] ?? null) !== null)<p class="af-small"><a href="{{ $d['buyer_link'] }}" target="_blank" rel="noopener noreferrer">{{ $ui->t('ui_document_buyer_link') }}</a> <span class="af-muted">{{ $ui->t('ui_document_buyer_link_note') }}</span></p>@endif
            @if(($d['emails'] ?? []) !== [])
                <p class="af-small">{{ $ui->t('ui_mail_log') }}: @foreach($d['emails'] as $m)@include('aFina::manager.partials.buyer-mail-state') · @endforeach
                    <a href="{{ $ui->url(['tab' => 'email', 'log_document' => $d['id']]) }}#af-mail-log">{{ $ui->t('ui_mail_log_open') }}</a></p>
            @endif
            @if(($d['corrections'] ?? null) !== null)@include('aFina::manager.partials.corrections')@endif
            @if($d['deadlines'] !== [])
                <table class="af-table">
                    <thead><tr><th>{{ $ui->t('ui_document_deadlines') }}</th><th>{{ $ui->t('ui_deadline_due') }}</th><th>{{ $ui->t('ui_status') }}</th><th>{{ $ui->t('ui_deadline_basis') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach($d['deadlines'] as $due)
                        @php($state = $due['state'] ?? null)
                        <tr>
                            <td><code>{{ $due['kind'] }}</code></td>
                            <td>{{ $due['due'] }} <span class="af-small af-muted">({{ $due['time_zone'] }})</span></td>
                            <td>
                                @if($state !== null)<span class="af-badge {{ $deadlineTone[$state] ?? '' }}">{{ $ui->t('ui_deadline_state_' . $state) }}</span>@endif
                                @if($state === 'fulfilled') <span class="af-small">{{ $ui->time($due['fulfilled_at']) }}@if($due['late']) · {{ $ui->t('ui_deadline_late') }}@endif @if($due['fulfilled_status']) · {{ $due['fulfilled_status'] }}@endif @if($due['evidence']) · <code>{{ $due['evidence'] }}</code>@endif</span>@endif
                                @if($state === 'waived') <span class="af-small">{{ $ui->time($due['waived_at']) }}@if($due['waived_by'] ?? null) · {{ $due['waived_by'] }}@endif @if($due['waive_reason'] ?? null) · {{ $due['waive_reason'] }}@endif</span>@endif
                                @if($state === 'not_applicable') <span class="af-small">{{ $ui->time($due['not_applicable_at']) }} · <code>{{ $due['not_applicable_code'] }}</code>@if($due['evidence']) · <code>{{ $due['evidence'] }}</code>@endif</span>@endif
                            </td>
                            <td class="af-small">{{ $due['basis'] ?? '' }}</td>
                            <td>
                                @if($canManage && in_array($state, ['open', 'warned', 'overdue'], true))
                                    <details class="af-act"><summary>{{ $ui->t('ui_deadline_waive') }}</summary>
                                        <form class="af-form" method="post" action="{{ $ui->action('documents/deadlines/waive') }}">
                                            @include('aFina::manager.partials.form')
                                            <input type="hidden" name="document" value="{{ $d['id'] }}">
                                            <input type="hidden" name="kind" value="{{ $due['kind'] }}">
                                            <p class="af-small">{{ $ui->t('ui_deadline_waive_hint') }}</p>
                                            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                            <button type="submit" class="af-btn">{{ $ui->t('ui_deadline_waive') }}</button>
                                        </form>
                                    </details>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
            @if($d['issued_at'] !== null && !in_array('original', array_column($d['files'], 'role'), true))<p class="af-small"><span class="af-badge is-warn">{{ $ui->t('ui_document_no_original') }}</span></p>@endif
            @if($d['files'] !== [])
                <table class="af-table">
                    <thead><tr><th>{{ $ui->t('ui_document_files') }}</th><th>{{ $ui->t('ui_type') }}</th><th>SHA-256</th><th class="num">{{ $ui->t('ui_size') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach($d['files'] as $f)
                        <tr>
                            <td>{{ $f['role'] }}@if($f['profile']) <span class="af-small af-muted">{{ $f['profile'] }}</span>@endif</td>
                            <td><code class="af-small">{{ $f['mime'] }}</code></td>
                            <td><code class="af-small">{{ substr($f['sha256'], 0, 16) }}…</code></td>
                            <td class="num">{{ $f['size'] }}</td>
                            <td>@if(!$f['available'])<span class="af-muted">{{ $ui->t('ui_document_erased') }}</span>@elseif($list['can_download'])<a href="{{ $ui->action('documents/file') }}?{{ http_build_query(['document' => $d['id'], 'file' => $f['id']]) }}">{{ $ui->t('ui_document_download') }}</a>@endif
                                @if(in_array($f['stored'] ?? null, ['missing', 'unknown'], true)) <span class="af-badge {{ $f['stored'] === 'missing' ? 'is-bad' : 'is-warn' }}">{{ $ui->t('ui_document_file_' . $f['stored']) }}</span>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
            @if($d['observations'] !== [])
                <details open><summary class="af-small">{{ $ui->t('ui_document_observations') }}</summary>
                    <p class="af-small af-muted">{{ $ui->t('ui_document_observations_note') }}</p>
                    <table class="af-table">
                        <thead><tr><th>{{ $ui->t('ui_observed_seen') }}</th><th>{{ $ui->t('ui_observed_what') }}</th><th>{{ $ui->t('ui_source') }}</th><th>{{ $ui->t('ui_observed_evidence') }}</th></tr></thead>
                        <tbody>
                        @foreach($d['observations'] as $o)
                            <tr>
                                <td class="af-small">{{ $ui->time($o['seen_at']) }}<br>{{ $ui->t('ui_observed_happened') }}: {{ $o['occurred_at'] === null ? $ui->t('ui_observed_not_told') : $ui->time($o['occurred_at']) }}</td>
                                <td><span class="af-badge {{ $o['standing'] ? 'is-warn' : '' }}">{{ $ui->t('ui_observed_' . $o['kind']) }}</span>@if(!$o['applied']) <span class="af-small af-muted">{{ $ui->t('ui_document_late') }}</span>@endif
                                    @if($o['kind'] === 'edited')
                                        @foreach($o['data'] as $field => $value)<br><span class="af-small"><code>{{ $field }}</code>@if(array_key_exists('observed', $value)): {{ $ui->t('ui_observed_issued') }} {{ $observed($value['issued']) }}, {{ $ui->t('ui_observed_now') }} {{ $observed($value['observed']) }}@endif</span>@endforeach
                                    @elseif($o['kind'] === 'file_replaced')
                                        <br><span class="af-small">{{ $o['data']['role'] }}: {{ $ui->t('ui_observed_issued') }} <code>{{ substr($o['data']['issued_sha256'], 0, 16) }}…</code>, {{ $ui->t('ui_observed_now') }} <code>{{ substr($o['data']['sha256'], 0, 16) }}…</code></span>
                                    @elseif($o['kind'] === 'followed')
                                        <br><span class="af-small">{{ $ui->t('ui_document_followed_' . $o['data']['relation']) }} <code>{{ $o['data']['number'] ?? $o['data']['external_id'] }}</code></span>
                                    @endif
                                </td>
                                <td class="af-small">{{ $o['source'] }}@if($o['actor'] ?? null) · {{ $o['actor'] }}@endif</td>
                                <td class="af-small">@if($o['reason'] ?? null){{ $o['reason'] }} @endif @if($o['evidence_kind']){{ $o['evidence_kind'] }} @endif @if($o['evidence'])<code>{{ $o['evidence'] }}</code> @endif @if($o['reconciliation_id']){{ $ui->t('ui_observed_reconciliation') }} <code>{{ $o['reconciliation_id'] }}</code>@endif</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </details>
            @endif
            @if($d['history'] !== [])
                <details><summary class="af-small">{{ $ui->t('ui_document_history') }}</summary>
                    <table class="af-table">
                        <thead><tr><th>{{ $ui->t('ui_time') }}</th><th>{{ $ui->t('ui_status') }}</th><th>{{ $ui->t('ui_source') }}</th><th></th></tr></thead>
                        <tbody>
                        @foreach($d['history'] as $h)
                            <tr>
                                <td class="af-small">{{ $ui->time($h['at']) }}</td>
                                <td>{{ $ui->t('ui_document_dimension_' . $h['dimension']) }}: <span class="af-badge {{ $tone[$h['status']] ?? '' }}">{{ $h['status'] }}</span>@if(!$h['applied']) <span class="af-small af-muted">{{ $ui->t('ui_document_late') }}</span>@endif</td>
                                <td class="af-small">{{ $h['source'] }}@if($h['actor'] ?? null) · {{ $h['actor'] }}@endif</td>
                                <td class="af-small">@if($h['reason'] ?? null){{ $h['reason'] }}@endif @if($h['evidence'])<code>{{ $h['evidence'] }}</code>@endif</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </details>
            @endif
        </section>
    @endforeach
    @include('aFina::manager.partials.pager', ['page' => $list['page'], 'more' => $list['has_more']])
@endif
