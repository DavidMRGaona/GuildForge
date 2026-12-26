<dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
    @foreach ($details as $label => $value)
        <div>
            <dt class="font-medium text-gray-500 dark:text-gray-400">{{ $label }}</dt>
            <dd class="mt-1 text-gray-950 dark:text-white">{{ $value }}</dd>
        </div>
    @endforeach
</dl>
