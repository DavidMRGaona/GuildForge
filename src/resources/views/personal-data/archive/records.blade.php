@foreach ($records as $record)
<h3 dir="auto">{{ $record->title }}</h3>
@if ($record->fields !== [])
<dl>
@foreach ($record->fields as $label => $value)
<dt dir="auto">{{ $label }}</dt>
<dd dir="auto">{{ $value }}</dd>
@endforeach
</dl>
@endif
@endforeach
