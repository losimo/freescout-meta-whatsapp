{{--
    Finestra i retenció del registre detallat.

    Aquest fitxer guarda el contingut dels missatges i els telèfons dels
    clients, i és l'únic lloc on l'esborrat no arriba: un fitxer rotatiu no
    es pot reescriure quan s'elimina una conversa. Per això el text explica
    per què val la pena una finestra curta, i per això la decisió és de qui
    administra i no nostra.

    Partial per poder-la renderitzar sola en un test, com el core_notice.
--}}
<div class="panel panel-default" style="margin-top:20px">
    <div class="panel-heading">{{ __('metawhatsapp::metawhatsapp.diagnostics_title') }}</div>
    <div class="panel-body">

        <h4 style="margin-top:0">{{ __('metawhatsapp::metawhatsapp.diagnostics_section_log') }}</h4>

        <p class="help-block" style="margin-bottom:15px">
            {{ __('metawhatsapp::metawhatsapp.diagnostics_help') }}
        </p>

        @if($debug['forced_env'])
            <div class="alert alert-info">
                {{ __('metawhatsapp::metawhatsapp.diagnostics_forced_env') }}
            </div>
        @endif

        <div class="form-group">
            <label class="col-sm-4 control-label">{{ __('metawhatsapp::metawhatsapp.diagnostics_state') }}</label>
            <div class="col-sm-8">
                <p class="form-control-static">
                    @if(!$debug['enabled'])
                        {{ __('metawhatsapp::metawhatsapp.diagnostics_off') }}
                    @elseif($debug['always'])
                        <span class="text-warning">{{ __('metawhatsapp::metawhatsapp.diagnostics_on_always') }}</span>
                    @elseif($debug['expires_at'])
                        <span class="text-warning">{{ __('metawhatsapp::metawhatsapp.diagnostics_on_until', ['date' => $debug['expires_at']->format('Y-m-d H:i')]) }}</span>
                    @else
                        <span class="text-warning">{{ __('metawhatsapp::metawhatsapp.diagnostics_on_always') }}</span>
                    @endif
                </p>
            </div>
        </div>

        <form method="POST" action="{{ route('metawhatsapp.diagnostics') }}" class="form-horizontal">
            {{ csrf_field() }}

            <div class="form-group">
                <label class="col-sm-4 control-label">{{ __('metawhatsapp::metawhatsapp.diagnostics_window') }}</label>
                <div class="col-sm-8">
                    {{-- The first option is not "off" but "leave it": the line
                         above says what the state is, and this dropdown is an
                         action. With "off" as the default, somebody who came to
                         change only the retention days would switch the log off
                         without noticing. After a save sent back for another
                         field it shows what was chosen, through old(), so saving
                         again does not quietly drop the window. --}}
                    <select name="debug_window" class="form-control" style="max-width:320px">
                        <option value=""{{ (string) old('debug_window', '') === '' ? ' selected' : '' }}>{{ __('metawhatsapp::metawhatsapp.diagnostics_window_keep') }}</option>
                        <option value="off"{{ (string) old('debug_window', '') === 'off' ? ' selected' : '' }}>{{ __('metawhatsapp::metawhatsapp.diagnostics_window_off') }}</option>
                        <option value="1"{{ (string) old('debug_window', '') === '1' ? ' selected' : '' }}>{{ trans_choice('metawhatsapp::metawhatsapp.diagnostics_window_days', 1, ['days' => 1]) }}</option>
                        <option value="3"{{ (string) old('debug_window', '') === '3' ? ' selected' : '' }}>{{ trans_choice('metawhatsapp::metawhatsapp.diagnostics_window_days', 3, ['days' => 3]) }}</option>
                        <option value="7"{{ (string) old('debug_window', '') === '7' ? ' selected' : '' }}>{{ trans_choice('metawhatsapp::metawhatsapp.diagnostics_window_days', 7, ['days' => 7]) }}</option>
                        <option value="30"{{ (string) old('debug_window', '') === '30' ? ' selected' : '' }}>{{ trans_choice('metawhatsapp::metawhatsapp.diagnostics_window_days', 30, ['days' => 30]) }}</option>
                        <option value="always"{{ (string) old('debug_window', '') === 'always' ? ' selected' : '' }}>{{ __('metawhatsapp::metawhatsapp.diagnostics_window_always') }}</option>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label class="col-sm-4 control-label">{{ __('metawhatsapp::metawhatsapp.diagnostics_retention') }}</label>
                <div class="col-sm-8">
                    <input type="number" name="debug_retention" class="form-control" style="max-width:120px"
                           min="0" max="365" value="{{ old('debug_retention', $debug['retention']) }}">
                    <p class="help-block">{{ __('metawhatsapp::metawhatsapp.diagnostics_retention_help') }}</p>
                </div>
            </div>

            <div class="form-group">
                <label class="col-sm-4 control-label">{{ __('metawhatsapp::metawhatsapp.account_events_title') }}</label>
                <div class="col-sm-8">
                    <div class="checkbox">
                        <label>
                            {{-- The hidden field, for the reason written above
                                 the identifiers box below. --}}
                            <input type="hidden" name="account_events" value="0">
                            <input type="checkbox" name="account_events" value="1"
                                   {{ old('account_events', \Modules\MetaWhatsApp\Support\AccountEventLog::isEnabled() ? '1' : '0') ? 'checked' : '' }}>
                            {{ __('metawhatsapp::metawhatsapp.account_events_enable') }}
                        </label>
                    </div>
                    <p class="help-block">{{ __('metawhatsapp::metawhatsapp.account_events_enable_help') }}</p>
                </div>
            </div>

            {{-- #67. The administrator's record of Meta errors, on by
                 default, with its own switch so that account_events keeps the
                 meaning it shipped with. The hidden field for the same reason
                 as the boxes around it. --}}
            <div class="form-group">
                <label class="col-sm-4 control-label">{{ __('metawhatsapp::metawhatsapp.meta_errors_title') }}</label>
                <div class="col-sm-8">
                    <div class="checkbox">
                        <label>
                            <input type="hidden" name="meta_errors" value="0">
                            <input type="checkbox" name="meta_errors" value="1"
                                   {{ old('meta_errors', \Modules\MetaWhatsApp\Support\ErrorRecord::isEnabled() ? '1' : '0') ? 'checked' : '' }}>
                            {{ __('metawhatsapp::metawhatsapp.meta_errors_enable') }}
                        </label>
                    </div>
                    <p class="help-block">{{ __('metawhatsapp::metawhatsapp.meta_errors_enable_help') }}</p>
                </div>
            </div>

            {{-- Issue #60. Whether the module may keep a customer's
                 identifiers in the audit records it writes to FreeScout's
                 activity log.

                 Both boxes show the stored value, except after a save sent
                 back for another field, when they show what was submitted,
                 like the window and the retention: otherwise a box ticked on
                 comes back unticked, and saving again after fixing the other
                 field turns it off without a word. An unticked box sends no
                 key, and old() would then fall back to the stored value and
                 tick it again, so each box has a hidden field of the same name
                 carrying 0, the pattern the channel form uses and a guard in
                 Tests/RegressionGuardsTest.php holds. What is stored is decided by the
                 controller alone: it turns a switch off before any of the
                 checks on this form and on only once they have all passed, so
                 a save the page reports as failed can only have switched one
                 off.

                 One setting for the whole installation, and the help text
                 carries all three of its costs. MarkoD argued both on #60:
                 a per-channel switch cannot be described truthfully, because
                 which channel receives Meta's announcement decides, and the
                 general name means the next record type that could carry an
                 identifier reads this setting instead of adding a box of its
                 own. --}}
            <h4>{{ __('metawhatsapp::metawhatsapp.audit_section') }}</h4>

            <div class="form-group">
                <label class="col-sm-4 control-label">{{ __('metawhatsapp::metawhatsapp.audit_keep_identifiers_label') }}</label>
                <div class="col-sm-8">
                    <div class="checkbox">
                        <label>
                            <input type="hidden" name="audit_keep_identifiers" value="0">
                            <input type="checkbox" name="audit_keep_identifiers" value="1"
                                   {{ old('audit_keep_identifiers', \Modules\MetaWhatsApp\Support\IdentityChangeAudit::keepsIdentifiers() ? '1' : '0') ? 'checked' : '' }}>
                            {{ __('metawhatsapp::metawhatsapp.audit_keep_identifiers') }}
                        </label>
                    </div>
                    <p class="help-block">{{ __('metawhatsapp::metawhatsapp.audit_keep_identifiers_help') }}</p>
                </div>
            </div>

            {{-- Issue #43. Who signs the module's automatic notes.

                 Read from the helper rather than from a view variable, like
                 the account events checkbox just above, so this partial can
                 still be rendered on its own in a test with only $debug.

                 The first option is the default, the installation's first
                 administrator (#68), and it is also what shows as selected
                 when the chosen user has been deleted since: the list only
                 offers live users, so the screen shows what actually happens
                 in a conversation. --}}
            {{-- old() first, for the same reason as every other field on this form:
                 a save sent back for another field shows what was chosen. A
                 refused author is not in the list, so nothing is selected and
                 the browser falls back to the default at the top. --}}
            @php($noteAuthorSelected = (int) old('note_author', \Modules\MetaWhatsApp\Support\NoteAuthor::configuredUserId()))
            <h4>{{ __('metawhatsapp::metawhatsapp.diagnostics_section_notes') }}</h4>

            <div class="form-group">
                <label class="col-sm-4 control-label">{{ __('metawhatsapp::metawhatsapp.note_author') }}</label>
                <div class="col-sm-8">
                    <select name="note_author" class="form-control" style="max-width:320px">
                        <option value="">{{ __('metawhatsapp::metawhatsapp.note_author_default') }}</option>
                        @foreach(\Modules\MetaWhatsApp\Support\NoteAuthor::selectableUsers() as $noteAuthorUser)
                            <option value="{{ $noteAuthorUser->id }}"
                                {{ $noteAuthorSelected === (int) $noteAuthorUser->id ? 'selected' : '' }}>
                                {{ $noteAuthorUser->getFullName() }}
                            </option>
                        @endforeach
                    </select>
                    <p class="help-block">{{ __('metawhatsapp::metawhatsapp.note_author_help') }}</p>
                </div>
            </div>

            <div class="form-group">
                <div class="col-sm-offset-4 col-sm-8">
                    <button type="submit" class="btn btn-primary">{{ __('metawhatsapp::metawhatsapp.save') }}</button>
                    <a href="{{ route('logs.app') }}" class="btn btn-link">{{ __('metawhatsapp::metawhatsapp.diagnostics_view_log') }}</a>
                    <a href="{{ route('metawhatsapp.account_events') }}" class="btn btn-link">{{ __('metawhatsapp::metawhatsapp.account_events_link') }}</a>
                    <a href="{{ route('metawhatsapp.erasure') }}" class="btn btn-link">{{ __('metawhatsapp::metawhatsapp.erasure_link') }}</a>
                </div>
            </div>
        </form>
    </div>
</div>
