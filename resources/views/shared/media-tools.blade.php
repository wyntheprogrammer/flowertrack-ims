<link rel="stylesheet" href="{{ asset('media-tools.css') }}?v={{ filemtime(public_path('media-tools.css')) }}">
@if(isset($catalogPhotos))
    <script type="application/json" id="catalogPhotos">@json($catalogPhotos)</script>
@endif
<script defer src="{{ asset('media-tools.js') }}?v={{ filemtime(public_path('media-tools.js')) }}"></script>
