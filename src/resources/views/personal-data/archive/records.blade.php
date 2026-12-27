@foreach ($records as ['record' => $record, 'files' => $files])
<h3 dir="auto">{{ $record->title }}</h3>
@if ($record->fields !== [] || $files !== [])
<dl>
@foreach ($record->fields as $label => $value)
<dt dir="auto">{{ $label }}</dt>
<dd dir="auto">{{ $value }}</dd>
@endforeach
@if ($files !== [])
<dt>{{ __('personal_data.archive.attachments') }}</dt>
<dd class="files">
<ul>
@foreach ($files as $file)
@if ($file->status === \App\Infrastructure\PersonalData\Exports\ArchivedAttachment::INCLUDED)
<li><a href="{{ $file->href() }}"><bdi>{{ $file->name }}</bdi></a> ({{ $file->size() }})</li>
@else
<li><bdi>{{ $file->name }}</bdi> ({{ $file->size() }}). {{ __('personal_data.archive.attachment_'.$file->status) }}</li>
@endif
@endforeach
</ul>
</dd>
@endif
</dl>
@endif
@endforeach
