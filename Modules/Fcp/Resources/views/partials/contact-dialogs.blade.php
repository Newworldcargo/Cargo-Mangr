@if ($canAddCustomer)
    <dialog class="fcp-contact-dialog" data-contact-dialog="client" aria-labelledby="fcp-client-heading">
        <form id="fcp-add-client">
            @csrf
            <h2 id="fcp-client-heading">Add client</h2>
            <p class="fcp-muted mt-2">Create a customer profile for <strong data-contact-branch></strong>.</p>
            <div class="fcp-grid mt-3">
                <div><label for="fcp-first-name">First name</label><input id="fcp-first-name" name="first_name" class="form-control" maxlength="80" required autofocus></div>
                <div><label for="fcp-last-name">Last name</label><input id="fcp-last-name" name="last_name" class="form-control" maxlength="79" required></div>
            </div>
            <label for="fcp-client-email" class="mt-3">Email</label>
            <input id="fcp-client-email" name="email" type="email" autocomplete="off" class="form-control" maxlength="191" required>
            <label for="fcp-client-phone" class="mt-3">Phone number with country code</label>
            <input id="fcp-client-phone" name="phone" type="tel" autocomplete="off" class="form-control" maxlength="40" placeholder="+260 97…" required>
            <p class="text-danger mt-2 mb-0" data-contact-error role="alert" hidden></p>
            <div class="fcp-actions fcp-dialog-actions mt-4">
                <button type="button" class="btn btn-outline-secondary" data-contact-cancel>Cancel</button>
                <button type="submit" class="btn btn-primary">Save client</button>
            </div>
        </form>
    </dialog>
@endif

<dialog class="fcp-contact-dialog" data-contact-dialog="supplier" aria-labelledby="fcp-supplier-heading">
    <form id="fcp-add-supplier">
        <h2 id="fcp-supplier-heading">Add supplier</h2>
        <p class="fcp-muted mt-2">This supplier will be available in search after you save the transaction.</p>
        <label for="fcp-new-supplier" class="mt-2">Supplier name</label>
        <input id="fcp-new-supplier" name="name" class="form-control" maxlength="160" required autofocus>
        <label for="fcp-new-supplier-phone" class="mt-3">Phone number with country code</label>
        <input id="fcp-new-supplier-phone" name="phone" type="tel" class="form-control" maxlength="32" placeholder="+86 138 0013 8000" required>
        <label for="fcp-new-supplier-email" class="mt-3">Email (optional)</label>
        <input id="fcp-new-supplier-email" name="email" type="email" class="form-control" maxlength="254">
        <div class="fcp-actions fcp-dialog-actions mt-4">
            <button type="button" class="btn btn-outline-secondary" data-contact-cancel>Cancel</button>
            <button type="submit" class="btn btn-primary">Use supplier</button>
        </div>
    </form>
</dialog>
