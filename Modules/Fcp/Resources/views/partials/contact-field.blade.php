<div class="fcp-contact" data-fcp-contact="{{ $type }}">
    <label for="{{ $type }}_name">{{ $label }}</label>
    <div class="fcp-contact-controls">
        <input id="{{ $type }}_name" name="{{ $type }}_name" class="form-control" maxlength="160" required
            value="{{ old($type . '_name') }}" placeholder="{{ $placeholder }}" autocomplete="off">
        @if ($canAdd)
            <button class="btn btn-outline-secondary" type="button" data-contact-add aria-haspopup="dialog">
                <i class="fas fa-plus" aria-hidden="true"></i> {{ $addLabel }}
            </button>
        @endif
    </div>
    @if ($type === 'client')
        <input type="hidden" name="client_id" value="{{ old('client_id') }}">
    @endif
    <div class="fcp-contact-results" role="region" aria-label="{{ $label }} search results" hidden>
        <div data-contact-message role="status"></div>
        <div data-contact-results></div>
    </div>
    <small class="fcp-muted" data-contact-selected role="status"></small>
</div>
