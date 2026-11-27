<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ServesPrivateFile;
use App\Models\Project;
use App\Models\ProjectFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ProjectFileController extends Controller
{
    use ServesPrivateFile;

    // Anyone working on the project can add files.
    public function store(Request $request, Project $project)
    {
        $this->authorize('update', $project);

        $request->validate([
            'file' => ['required', 'file', 'max:51200'], // 50MB
        ]);

        $uploaded = $request->file('file');
        $disk = config('filesystems.private_disk');

        return $project->files()->create([
            'user_id' => $request->user()->id,
            'disk' => $disk,
            'path' => $uploaded->store('project-files', $disk),
            'filename' => $uploaded->getClientOriginalName(),
            'mime_type' => $uploaded->getClientMimeType(),
            'size' => $uploaded->getSize(),
        ])->load('user:id,name');
    }

    // The file, for staff who can see its project. A Bonsai proposal is
    // money: like the app's own proposals, those without the Proposals
    // permission see only the accepted ones.
    public function show(Request $request, ProjectFile $file)
    {
        $this->authorize('view', $file->project);
        abort_if($file->bonsai_proposal_id && ! $request->user()->hasPermission('proposals')
            && ($file->bonsai['status'] ?? null) !== 'accepted', 403);

        return $this->respondWithPrivateFile($file->disk, $file->path, $file->filename);
    }

    // Uploads only: a Bonsai proposal is the record of what was sent.
    public function destroy(ProjectFile $file)
    {
        $this->authorize('update', $file->project);
        abort_if($file->bonsai_proposal_id !== null, 403);

        Storage::disk($file->disk)->delete($file->path);
        $file->delete();

        return response()->noContent();
    }
}
