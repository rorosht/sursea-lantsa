<?php

namespace App\Http\Controllers\Admin;

use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Handles operator application reviews, secure PDF document streaming, and operator route-request approvals.
 */
class AdminApprovalController extends AdminBaseController
{
    public function approvals()
    {
        return view('admin.approvals', [
            'applications' => self::applications(),
            'pending' => self::pendingCount(),
            'routeRequests' => self::pendingRouteRequests(),
            'pendingRouteReqs' => self::pendingRouteRequestsCount(),
        ]);
    }

    public function approvalShow(string $applicationId)
    {
        $application = self::applications()[$applicationId] ?? abort(404);

        return view('admin.approval-review', [
            'app' => $application,
            'documents' => array_values($application['documents'] ?? []),
        ]);
    }

    public function approvalFiles(Request $request, string $applicationId, int $fileIndex = 0)
    {
        $application = self::applications()[$applicationId] ?? abort(404);
        $documents = array_values(is_array($application['documents'] ?? null) ? $application['documents'] : []);
        $fileIndex = ($fileIndex >= 0 && $fileIndex < count($documents)) ? $fileIndex : 0;

        return view('admin.approval-file-view', [
            'app' => $application,
            'documents' => $documents,
            'activeIndex' => $fileIndex,
            'activeDoc' => $documents[$fileIndex] ?? null,
        ]);
    }

    public function approvalFileStream(Request $request, string $applicationId, int $fileIndex = 0)
    {
        $application = self::applications()[$applicationId] ?? abort(404);
        $documents = array_values(is_array($application['documents'] ?? null) ? $application['documents'] : []);
        $selectedDocument = $documents[$fileIndex] ?? abort(404);

        $relativePath = $selectedDocument['path'];
        if (Storage::disk('local')->exists($relativePath)) {
            $pdfContents = Storage::disk('local')->get($relativePath);
        } else {
            $fullFilePath = storage_path('app/'.$relativePath);
            if (! is_file($fullFilePath)) {
                abort(404, 'Uploaded PDF file not found on disk.');
            }
            $pdfContents = file_get_contents($fullFilePath);
        }

        $rawName = ($selectedDocument['name'] ?? '') ?: (($selectedDocument['filename'] ?? '') ?: 'operator-document.pdf');
        $downloadFileName = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename((string) $rawName)) ?? 'operator-document.pdf';
        if (in_array($downloadFileName, ['', '.', '..'], true)) {
            $downloadFileName = 'operator-document.pdf';
        }
        if (! str_ends_with(strtolower($downloadFileName), '.pdf')) {
            $downloadFileName .= '.pdf';
        }

        return response($pdfContents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$downloadFileName.'"',
        ]);
    }

    public function approvalDecide(Request $request, string $applicationId)
    {
        $operatorUser = $this->findOperatorByApplicationId($applicationId);
        if ($operatorUser === null) {
            abort(404);
        }

        $formData = $request->validate([
            'decision' => 'required|in:Approved,Needs info,Rejected',
            'note' => 'nullable|string|max:500',
        ]);

        $operatorUser->application_status = $formData['decision'];
        $operatorUser->approved = ($formData['decision'] === 'Approved');
        $operatorUser->decision_note = $request->filled('note') ? trim((string) $formData['note']) : null;
        $operatorUser->save();

        if ($formData['decision'] !== 'Approved') {
            $operatorUser->tokens()->delete();
        }

        $this->recordAudit('Operator Approvals', 'Marked application as '.$formData['decision'], $applicationId.' ('.$operatorUser->business.')');

        return redirect()->back()
            ->with('status', 'Application '.$applicationId.' updated to "'.$formData['decision'].'".');
    }

    public function approvalDelete(string $applicationId)
    {
        $operatorUser = $this->findOperatorByApplicationId($applicationId);

        if (! $operatorUser) {
            return redirect()->route('admin.approvals')
                ->withErrors(['approval' => 'Operator application '.$applicationId.' could not be found.']);
        }

        self::deleteUserDocuments($operatorUser);
        Manifest::where('user_id', $operatorUser->id)->update(['username' => null]);
        PassengerTransaction::where('user_id', $operatorUser->id)->update(['username' => null]);
        $operatorUser->tokens()->delete();
        $operatorUser->delete();

        $this->recordAudit('Operator Approvals', 'Deleted operator application', $applicationId);

        return redirect()->route('admin.approvals')
            ->with('status', 'Operator application '.$applicationId.' deleted.');
    }

    public function routeRequestDecide(Request $request, string $requestCode)
    {
        $formData = $request->validate([
            'decision' => 'required|in:Approved,Rejected',
        ]);

        $routeRequest = RouteRequest::where('code', $requestCode)->firstOrFail();
        $routeLabel = $routeRequest->route;

        if ($formData['decision'] === 'Approved') {
            self::promoteApprovedRouteRequest($routeRequest);
        } else {
            $routeRequest->status = 'Rejected';
            $routeRequest->save();
        }

        $this->recordAudit('Route Requests', 'Marked route request as '.$formData['decision'], $requestCode.' ('.$routeLabel.')');

        $message = $formData['decision'] === 'Approved'
            ? 'Operator route request '.$requestCode.' approved, added to Lantsa directory, and removed from pending requests.'
            : 'Operator route request '.$requestCode.' marked as Rejected.';

        return redirect()->back()->with('status', $message);
    }

    public function routeRequestDelete(string $requestCode)
    {
        RouteRequest::where('code', $requestCode)->delete();

        $this->recordAudit('Route Requests', 'Deleted route request', $requestCode);

        return redirect()->back()
            ->with('status', 'Operator route request '.$requestCode.' deleted.');
    }
}
