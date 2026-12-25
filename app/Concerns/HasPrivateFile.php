<?php

namespace App\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * For models whose "file_path" is a medical or identity document.
 *
 * The file lives on the private disk and is only reachable through a temporary
 * signed link. Links are only created for a logged-in user allowed to view the
 * document, and that permission is checked again each time a link is opened.
 */
trait HasPrivateFile
{
    /**
     * Name of the signed route serving the file.
     */
    abstract protected function fileRouteName(): string;

    /**
     * Whether this user may open the document.
     */
    abstract public function isViewableBy(User $user): bool;

    /**
     * Get the current user's temporary link to the document, valid for 30 to 60
     * minutes, or null when nobody is logged in or the user may not view it.
     *
     * The expiry is aligned on half hours so the link stays identical between
     * two refreshes, which lets the apps reuse a file they already downloaded.
     */
    public function getUrlAttribute(): ?string
    {
        $viewer = Auth::user() ?? Auth::guard('api')->user();

        if (! $viewer instanceof User || ! $this->isViewableBy($viewer)) {
            return null;
        }

        $path = URL::temporarySignedRoute(
            $this->fileRouteName(),
            now()->ceilMinutes(30)->addMinutes(30),
            ['document' => $this->getKey(), 'viewer' => $viewer->getKey()],
            absolute: false,
        );

        return rtrim((string) config('app.url'), '/').$path;
    }

    /**
     * Stream the document. Only harmless types are displayed by the browser.
     */
    public function fileResponse(): StreamedResponse
    {
        $disk = Storage::disk('local');

        if (! $disk->exists($this->file_path)) {
            abort(404, 'Fichier introuvable.');
        }

        $isDisplayable = in_array($disk->mimeType($this->file_path), [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'image/webp',
        ], true);

        return $disk->response($this->file_path, $this->original_name, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], $isDisplayable ? 'inline' : 'attachment');
    }
}
