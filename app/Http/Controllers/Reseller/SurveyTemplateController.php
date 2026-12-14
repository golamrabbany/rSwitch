<?php

namespace App\Http\Controllers\Reseller;

use App\Http\Controllers\Controller;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\VoiceFile;
use App\Services\VoiceFileService;
use Illuminate\Http\Request;

class SurveyTemplateController extends Controller
{
    public function index(Request $request)
    {
        $authUser = auth()->user();

        $query = SurveyTemplate::with(['user', 'client'])
            ->visibleTo($authUser);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->search . '%');
        }

        $templates = $query->orderByDesc('created_at')->paginate(\App\Support\PerPage::resolve(20));

        $baseQuery = SurveyTemplate::visibleTo($authUser);
        $stats = [
            'total' => (clone $baseQuery)->count(),
            'draft' => (clone $baseQuery)->where('status', 'draft')->count(),
            'pending' => (clone $baseQuery)->where('status', 'pending')->count(),
            'approved' => (clone $baseQuery)->where('status', 'approved')->count(),
            'rejected' => (clone $baseQuery)->where('status', 'rejected')->count(),
        ];

        return view('reseller.survey-templates.index', compact('templates', 'stats'));
    }

    public function create()
    {
        $clients = User::whereIn('id', auth()->user()->descendantIds())
            ->where('role', 'client')
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'balance']);

        $clientsJson = $clients->map(function ($c) {
            return ['id' => $c->id, 'name' => $c->name, 'email' => $c->email, 'balance' => (float) $c->balance];
        })->values();

        return view('reseller.survey-templates.create', compact('clients', 'clientsJson'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'client_id' => 'required|exists:users,id',
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:500',
        ]);

        $authUser = auth()->user();
        $client = User::findOrFail($request->client_id);
        abort_unless(in_array((int) $client->id, $authUser->descendantIds()), 403);

        // Build config from survey_questions
        $questions = [];
        $qNum = 0;
        foreach ($request->input('survey_questions', []) as $idx => $sq) {
            $type = $sq['type'] ?? 'question';
            $key = $type === 'intro' ? 'intro' : 'q' . (++$qNum);

            $q = [
                'key' => $key,
                'type' => $type,
                'label' => $sq['label'] ?? '',
            ];

            // Voice file (AJAX-uploaded)
            if (!empty($sq['voice_file_id'])) {
                $vf = VoiceFile::find($sq['voice_file_id']);
                if ($vf) {
                    $q['voice_file_id'] = $vf->id;
                    $q['voice_file_path'] = $vf->file_path_asterisk;
                }
            }

            if ($type === 'question') {
                $q['max_digits'] = (int) ($sq['max_digits'] ?? 1);
                $q['timeout'] = (int) ($sq['timeout'] ?? 10);
                $q['max_retries'] = (int) ($sq['max_retries'] ?? 2);
                $options = [];
                foreach ($sq['options'] ?? [] as $opt) {
                    if (!empty($opt['digit']) && !empty($opt['label'])) {
                        $options[$opt['digit']] = $opt['label'];
                    }
                }
                $q['options'] = $options;
            }

            $questions[] = $q;
        }

        $template = SurveyTemplate::create([
            'user_id' => $authUser->id,
            'client_id' => $client->id,
            'name' => $request->name,
            'description' => $request->description,
            'status' => $request->input('action') === 'draft' ? 'draft' : 'pending',
            'config' => !empty($questions) ? ['version' => 2, 'questions' => $questions] : null,
            'created_by' => $authUser->id,
        ]);

        $msg = $template->status === 'draft'
            ? "Survey template saved as draft."
            : "Survey template submitted for approval.";

        return redirect()->route('reseller.survey-templates.index')->with('success', $msg);
    }

    public function show(SurveyTemplate $surveyTemplate)
    {
        $authUser = auth()->user();
        abort_unless($surveyTemplate->user_id === $authUser->id || in_array($surveyTemplate->client_id, $authUser->descendantIds()), 403);

        $surveyTemplate->load(['user', 'client', 'approvedBy']);

        return view('reseller.survey-templates.show', compact('surveyTemplate'));
    }

    public function edit(SurveyTemplate $surveyTemplate)
    {
        $authUser = auth()->user();
        abort_unless($surveyTemplate->user_id === $authUser->id || in_array($surveyTemplate->client_id, $authUser->descendantIds()), 403);
        abort_unless(in_array($surveyTemplate->status, ['draft', 'pending']), 403, 'Only draft or pending templates can be edited.');

        $surveyTemplate->load('client');

        return view('reseller.survey-templates.edit', compact('surveyTemplate'));
    }

    public function update(Request $request, SurveyTemplate $surveyTemplate)
    {
        $authUser = auth()->user();
        abort_unless($surveyTemplate->user_id === $authUser->id || in_array($surveyTemplate->client_id, $authUser->descendantIds()), 403);
        abort_unless(in_array($surveyTemplate->status, ['draft', 'pending']), 403, 'Only draft or pending templates can be edited.');

        $request->validate([
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:500',
        ]);

        // Build config from survey_questions
        $questions = [];
        $qNum = 0;
        foreach ($request->input('survey_questions', []) as $idx => $sq) {
            $type = $sq['type'] ?? 'question';
            $key = $type === 'intro' ? 'intro' : 'q' . (++$qNum);

            $q = [
                'key' => $key,
                'type' => $type,
                'label' => $sq['label'] ?? '',
            ];

            if (!empty($sq['voice_file_id'])) {
                $vf = VoiceFile::find($sq['voice_file_id']);
                if ($vf) {
                    $q['voice_file_id'] = $vf->id;
                    $q['voice_file_path'] = $vf->file_path_asterisk;
                }
            }

            if ($type === 'question') {
                $q['max_digits'] = (int) ($sq['max_digits'] ?? 1);
                $q['timeout'] = (int) ($sq['timeout'] ?? 10);
                $q['max_retries'] = (int) ($sq['max_retries'] ?? 2);
                $options = [];
                foreach ($sq['options'] ?? [] as $opt) {
                    if (!empty($opt['digit']) && !empty($opt['label'])) {
                        $options[$opt['digit']] = $opt['label'];
                    }
                }
                $q['options'] = $options;
            }

            $questions[] = $q;
        }

        $status = $request->input('action') === 'draft' ? 'draft' : $surveyTemplate->status;

        $surveyTemplate->update([
            'name' => $request->name,
            'description' => $request->description,
            'config' => !empty($questions) ? ['version' => 2, 'questions' => $questions] : $surveyTemplate->config,
            'status' => $status,
        ]);

        return redirect()->route('reseller.survey-templates.show', $surveyTemplate)
            ->with('success', 'Survey template updated.');
    }

    public function uploadVoiceFile(Request $request)
    {
        $request->validate([
            'voice_file' => 'required|file|mimes:wav,mp3|max:10240',
            'label' => 'nullable|string|max:200',
        ]);

        $voiceFileService = app(VoiceFileService::class);
        $vf = $voiceFileService->upload($request->file('voice_file'), auth()->user(), $request->input('label', 'Survey Audio'));

        // Reseller uploads are always pending
        $vf->update(['status' => 'pending']);

        return response()->json([
            'id' => $vf->id,
            'name' => $vf->name,
            'duration' => $vf->duration,
            'format' => $vf->format,
            'status' => $vf->status,
            'file_path_asterisk' => $vf->file_path_asterisk,
        ]);
    }
}
