@extends('layouts.app')

@section('title_full', __('metawhatsapp::metawhatsapp.templates_picker_title'))

@section('content')
<div class="section-heading">
    {{ __('metawhatsapp::metawhatsapp.templates_picker_title') }}
</div>

<div class="container" style="margin-top:20px">
    <div class="row">
        <div class="col-xs-12 col-md-8 col-md-offset-2">
            @include('partials/flash_messages')

            <p>
                {{-- T26: named and not url()->previous(). "Previous" prefers the
                     Referer, so after a refused send, or after arriving from
                     anywhere but the conversation, it pointed at this page
                     itself and the link led nowhere. --}}
                <a href="{{ route('conversations.view', ['id' => $conversation->id]) }}">{{ __('metawhatsapp::metawhatsapp.templates_picker_back') }}</a>
            </p>

            @if($errors->has('send_template'))
                <div class="alert alert-danger">{{ $errors->first('send_template') }}</div>
            @endif

            <p>
                <a href="{{ route('metawhatsapp.browse_templates', ['id' => $conversation->id, 'refresh' => 1]) }}">{{ __('metawhatsapp::metawhatsapp.templates_picker_refresh') }}</a>
            </p>

            {{-- #86: same pending rule and same markup as the banner. --}}
            @php($availableAt = !empty($pending) ? \Modules\MetaWhatsApp\Support\PendingTemplate::availableAt($pending)->toIso8601String() : null)
            @php($unresolved = !empty($pending) && \Modules\MetaWhatsApp\Support\PendingTemplate::unresolved($pending))
            @if(!empty($pending))
                <div class="alert alert-info" data-metawhatsapp-available-at="{{ $availableAt }}" data-metawhatsapp-pending-note
                    @if($unresolved) data-metawhatsapp-pending-check="{{ route('metawhatsapp.window_state', ['id' => $conversation->id]) }}"@endif>
                    {{ \Modules\MetaWhatsApp\Support\PendingTemplate::line($pending) }}
                </div>
                @if($unresolved)
                    <div class="alert alert-warning" style="display: none;" data-metawhatsapp-unconfirmed-at="{{ $availableAt }}">
                        {{ \Modules\MetaWhatsApp\Support\PendingTemplate::unconfirmedLine($pending) }}
                    </div>
                @endif
            @elseif(!empty($unconfirmed))
                <div class="alert alert-warning">
                    {{ \Modules\MetaWhatsApp\Support\PendingTemplate::unconfirmedLine($unconfirmed) }}
                </div>
            @endif

            @if(!empty($result['credentials_unreadable']))
                {{-- The channel settings are admin-only: an agent is told
                     to ask an administrator instead of going to a 403 (#87). --}}
                <div class="alert alert-danger">
                    @if(auth()->user() && auth()->user()->isAdmin())
                        {{ __('metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable') }}
                    @else
                        {{ __('metawhatsapp::metawhatsapp.credentials_unreadable_agent') }}
                    @endif
                </div>
            @elseif(!$result['ok'])
                <div class="alert alert-danger">
                    {{ __('metawhatsapp::metawhatsapp.templates_picker_fetch_error', ['error' => $result['error_message'] ?: '-']) }}
                </div>
            @elseif(empty($result['templates']))
                <p class="text-muted">{{ __('metawhatsapp::metawhatsapp.templates_picker_empty') }}</p>
            @else
                @if(!empty($result['incomplete']))
                    <div class="alert alert-warning">
                        {{ __('metawhatsapp::metawhatsapp.templates_picker_incomplete_' . ($result['incomplete'] === 'ceiling' ? 'ceiling' : 'error'), ['pages' => $result['pages_read'], 'count' => count($result['templates'])]) }}
                    </div>
                @endif

                @foreach($result['templates'] as $template)
                    <div class="panel panel-default">
                        <div class="panel-heading">
                            <strong>{{ $template['name'] }}</strong>
                            <span class="text-muted">({{ $template['language'] }}, {{ $template['category'] }})</span>
                        </div>
                        <div class="panel-body">
                            @if($template['header_text'])
                                <p><strong>{{ $template['header_text'] }}</strong></p>
                            @endif
                            @if($template['body'])
                                <p style="font-style:italic;white-space:pre-wrap">{{ $template['body'] }}</p>
                            @endif

                            @if(!empty($template['blocked']))
                                @php($reason = $template['blocked']['reason'])
                                @if($reason === 'media')
                                    @php($line = __('metawhatsapp::metawhatsapp.template_blocked_media', ['media' => __('metawhatsapp::metawhatsapp.template_media_' . $template['blocked']['media'])]))
                                @elseif($reason === 'component')
                                    @php($rawPart = (string) $template['blocked']['part'])
                                    @php($partKey = 'metawhatsapp::metawhatsapp.template_part_' . ($rawPart === 'product' ? 'product_header' : $rawPart))
                                    @if(preg_match('/^[a-z_]+$/', $rawPart) && \Lang::has($partKey))
                                        @php($line = __('metawhatsapp::metawhatsapp.template_blocked_part', ['part' => __($partKey)]))
                                    @else
                                        @php($line = __('metawhatsapp::metawhatsapp.template_blocked_part_unnamed'))
                                    @endif
                                @else
                                    @php($line = __('metawhatsapp::metawhatsapp.template_blocked_variables'))
                                @endif
                                <p class="text-muted"@if($reason === 'component' && $rawPart !== '' && auth()->user() && auth()->user()->isAdmin()) title="{{ $rawPart }}"@endif>{{ $line }}</p>
                            @else
                            <form method="POST" action="{{ route('metawhatsapp.send_dynamic_template', ['id' => $conversation->id]) }}"
                                data-metawhatsapp-send-once @if($availableAt) data-metawhatsapp-available-at="{{ $availableAt }}"@endif>
                                {{ csrf_field() }}
                                <input type="hidden" name="template_token" value="{{ $template['shape_token'] }}">

                                @foreach($template['fields'] as $field)
                                    <div class="form-group{{ isset($template['failed_field']) && $template['failed_field'] === $field['id'] ? ' has-error' : '' }}">
                                        @if($field['slot'] === 'header')
                                            @php($label = __('metawhatsapp::metawhatsapp.template_field_header'))
                                        @elseif($field['slot'] === 'button')
                                            @php($label = __('metawhatsapp::metawhatsapp.template_field_button', ['text' => (string) $field['button_text']]))
                                        @elseif($template['format'] === 'named')
                                            @php($label = $field['key'])
                                        @else
                                            @php($label = __('metawhatsapp::metawhatsapp.template_variable_label', ['n' => $field['key']]))
                                        @endif
                                        <label>{{ $label }}</label>
                                        <input type="text" name="values[{{ $field['slot'] }}][{{ $field['slot'] === 'button' ? $field['button_index'] : $field['key'] }}]" class="form-control" required maxlength="{{ $field['max_length'] }}" value="{{ $template['refill'][$field['id']] ?? '' }}"@if($field['example'] !== null && $field['example'] !== '') placeholder="{{ $field['example'] }}"@endif>
                                        @if(isset($template['failed_field']) && $template['failed_field'] === $field['id'] && !empty($template['failed_problem']))
                                            <span class="help-block">{{ $template['failed_problem'] === 'control'
                                                ? __('metawhatsapp::metawhatsapp.template_value_control', ['field' => $label])
                                                : __('metawhatsapp::metawhatsapp.' . ($field['slot'] === 'button' ? 'template_value_too_long_link' : 'template_value_too_long'), ['field' => $label, 'max' => (int) $field['max_length']]) }}</span>
                                        @endif
                                    </div>
                                @endforeach

                                <button type="submit" class="btn btn-default btn-sm"@if($availableAt) disabled @endif>
                                    <i class="glyphicon glyphicon-send"></i>
                                    {{ __('metawhatsapp::metawhatsapp.template_send_button') }}
                                </button>
                            </form>
                            @endif
                        </div>
                    </div>
                @endforeach
            @endif
        </div>
    </div>
</div>
@endsection
