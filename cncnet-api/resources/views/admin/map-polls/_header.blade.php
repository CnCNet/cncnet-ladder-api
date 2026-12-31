@section('feature')
    <x-hero-with-video video="{{ \App\Models\URLHelper::getVideoUrlbyAbbrev('ra2') }}">
        <x-slot name="title">Map Polls</x-slot>

        <div class="mini-breadcrumb d-none d-lg-flex">
            <div class="mini-breadcrumb-item">
                <a href="/"><span class="material-symbols-outlined">home</span></a>
            </div>
            <div class="mini-breadcrumb-item">
                <a href="/admin"><span class="material-symbols-outlined">admin_panel_settings</span></a>
            </div>
        </div>
    </x-hero-with-video>
@endsection

@section('breadcrumb')
    <nav aria-label="breadcrumb" class="breadcrumb-nav">
        <div class="container">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/"><span class="material-symbols-outlined">home</span></a></li>
                <li class="breadcrumb-item">
                    <a href="/admin"><span class="material-symbols-outlined pe-3">admin_panel_settings</span>Admin</a>
                </li>
                <li class="breadcrumb-item active">
                    <a href="{{ route('admin.map-polls.ladder', $ladder->id) }}">Map polls</a>
                </li>
            </ol>
        </div>
    </nav>
@endsection
