<?php

namespace App\Livewire;

use App\Models\Media;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\WithFileUploads;

class MediaManager extends Component
{
    use WithFileUploads;

    public $mediableType;

    public $mediableId;

    public $files = [];

    public $description = '';

    // Etichetta mostrata sopra l'input file. Passa stringa vuota per
    // nasconderla quando c'è già un'intestazione esterna.
    public $label = 'Foto';

    protected $listeners = ['refreshMedia' => '$refresh'];

    public function mount($mediableType, $mediableId, $label = 'Foto')
    {
        $this->mediableType = $mediableType;
        // mediable_id è VARCHAR nel DB per supportare i token TempMedia (es.
        // "temp_abc_1"): non castare a int, altrimenti i token stringa
        // diventano 0 e i Media caricati prima del save restano orfani.
        $this->mediableId = (string) $mediableId;
        $this->label = $label;
    }

    public function updatedFiles()
    {
        Log::info('[MediaDiag] updatedFiles hit', [
            'mediableType' => $this->mediableType,
            'mediableId' => $this->mediableId,
            'files_count' => is_array($this->files) ? count($this->files) : 0,
            'files_names' => collect($this->files ?? [])->map(fn ($f) => is_object($f) && method_exists($f, 'getClientOriginalName') ? $f->getClientOriginalName() : 'n/a')->all(),
        ]);

        // Auto-upload: se l'utente seleziona file e poi clicca "Salva" del form
        // padre senza passare da un bottone intermedio, i file vanno comunque
        // persistiti subito come Media. Altrimenti il controller @store non
        // trova nulla da ri-parentizzare e la foto viene silenziosamente persa.
        if (empty($this->files)) {
            Log::warning('[MediaDiag] updatedFiles: files empty, early return');
            return;
        }

        try {
            $this->uploadFiles();
        } finally {
            // Sblocca il submit del form padre sia su successo che su errore
            // di validazione (il dispatch viene emesso prima che Livewire
            // ripropaghi l'eventuale ValidationException).
            $this->dispatch('media-busy-end');
        }
    }

    public function uploadFiles()
    {
        Log::info('[MediaDiag] uploadFiles start', [
            'mediableType' => $this->mediableType,
            'mediableId' => $this->mediableId,
        ]);

        try {
            $this->validate([
                'files.*' => 'required|file|mimes:pdf,jpg,jpeg,png,gif,zip|max:10240',
            ], [
                'files.*.required' => 'Seleziona almeno un file',
                'files.*.file' => 'Il file non è valido',
                'files.*.mimes' => 'Sono accettati solo file PDF, immagini (JPG, PNG, GIF) e ZIP',
                'files.*.max' => 'Il file non può superare i 10MB',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::warning('[MediaDiag] uploadFiles validation failed', [
                'errors' => $e->errors(),
                'files_mime' => collect($this->files ?? [])->map(fn ($f) => is_object($f) && method_exists($f, 'getMimeType') ? $f->getMimeType() : 'n/a')->all(),
                'files_size' => collect($this->files ?? [])->map(fn ($f) => is_object($f) && method_exists($f, 'getSize') ? $f->getSize() : 'n/a')->all(),
            ]);
            throw $e;
        }

        foreach ($this->files as $file) {
            $fileName = $file->getClientOriginalName();
            $filePath = $file->store('media', 'public');

            // Supporta sia mediable reali che temporanei (TempMedia)
            $media = Media::create([
                'mediable_type' => $this->mediableType,
                'mediable_id' => $this->mediableId,
                'file_name' => $fileName,
                'file_path' => $filePath,
                'file_type' => $file->getMimeType(),
                'file_size' => $file->getSize(),
                'description' => $this->description,
            ]);

            Log::info('[MediaDiag] Media persisted', [
                'media_id' => $media->id,
                'mediable_type' => $media->mediable_type,
                'mediable_id' => $media->mediable_id,
                'file_name' => $fileName,
                'file_path' => $filePath,
            ]);
        }

        $this->reset(['files', 'description']);
        session()->flash('success', 'File caricati con successo!');
    }

    public function deleteMedia($mediaId)
    {
        $media = Media::find($mediaId);

        // Supporta eliminazione sia per mediable reali che temporanei
        if ($media && $media->mediable_type === $this->mediableType && $media->mediable_id == $this->mediableId) {
            Storage::disk('public')->delete($media->file_path);
            $media->delete();

            session()->flash('success', 'File eliminato con successo!');
        }
    }

    public function downloadMedia($mediaId)
    {
        $media = Media::find($mediaId);

        // Supporta download sia per mediable reali che temporanei
        if ($media && $media->mediable_type === $this->mediableType && $media->mediable_id == $this->mediableId) {
            return Storage::disk('public')->download($media->file_path, $media->file_name);
        }
    }

    public function render()
    {
        // Supporta recupero sia per mediable reali che temporanei
        $media = Media::where('mediable_type', $this->mediableType)
            ->where('mediable_id', $this->mediableId)
            ->orderBy('created_at', 'desc')
            ->get();

        return view('livewire.media-manager', [
            'media' => $media,
        ]);
    }
}
