<div class="flex flex-wrap gap-3">
    @foreach ($getRecord()->photo_urls ?? [] as $idx => $path)
        <a href="{{ route('erp.khata.photo', ['khataLog' => $getRecord()->id, 'index' => $idx]) }}"
           target="_blank"
           class="inline-flex items-center rounded-lg border border-stone-200 bg-stone-50 px-3 py-2 text-xs font-medium text-stone-800 hover:bg-stone-100">
            View Khata Photo #{{ $idx + 1 }}
        </a>
    @endforeach
</div>
