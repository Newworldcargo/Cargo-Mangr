@if ($errors->getBag('consignmentImport')->any())
    <div class="alert alert-danger" role="alert">
        <strong>Could not open the import preview.</strong>
        <ul class="mb-0">
            @foreach ($errors->getBag('consignmentImport')->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>
@endif
