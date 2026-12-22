@extends('larena-admin::layouts.app')

@section('title', $heading . ' — ' . $structureLabel)
@section('eyebrow', $structureId)
@section('heading', $heading)
@section('description', $structureLabel)

@section('content')
{{-- The page editor of a record's page document: one screen per page. The Framework's sf-editor, described by the
     controller and drawn by the shared renderer; form-state.js hands it the document port on its data-* addresses.
     The editor fills its parent (the element itself is display: contents), so the parent is a column with a height
     (the Framework's own utilities, as the editor set's host example has them). The warnings and «Перевести» stand
     outside that column: in it they would be squeezed and lose their buttons. --}}
<div class="larena-storage larena-storage-document-editor flex flex-col gap-1" data-larena-storage-section="document-editor">
    {{ $notices }}
    @if ($content !== null)
        <div class="flex flex-col h-screen-3/4">{{ $content }}</div>
    @endif
    <p><a href="{{ $recordPath }}">{{ __('larena-storage::admin.section.document_editor.back') }}</a></p>
</div>
@endsection
