<section id="{{ $anchor }}" aria-labelledby="{{ $anchor }}-titulo">
<h2 id="{{ $anchor }}-titulo">{{ $source->label }}</h2>
<ul class="soft">
@foreach ($source->categories as $category)
<li>{{ __('personal_data.archive.category', ['what' => rtrim($category->label, '. '), 'purpose' => rtrim($category->purpose, '. '), 'basis' => $category->legalBasis->label()]) }}</li>
@endforeach
</ul>
<p class="soft"><a href="{{ $file }}">{{ __('personal_data.archive.json', ['source' => $source->label]) }}</a></p>
@if ($empty)
<p>{{ __('personal_data.archive.nothing') }}</p>
@endif
