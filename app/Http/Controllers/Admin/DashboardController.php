<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Registration\Position;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardController
{
    public function __invoke(Request $request): Response
    {
        $input = $request->query('position');
        $position = is_string($input) ? Position::tryFrom($input)?->value : null;
        $eligible = DB::table('reward_eligibilities')->when($position, fn ($query) => $query->where('position', $position));
        $allActive = DB::table('registrations')->where('active', true);
        $active = (clone $allActive)->when($position, fn ($query) => $query->where('position', $position));
        $participantQuery = DB::table('participants')->whereIn('registration_id', (clone $active)->select('id'));
        $eligibleCount = (clone $eligible)->count();
        $registered = (clone $eligible)->whereIn('id', $allActive->whereNotNull('reward_eligibility_id')->select('reward_eligibility_id'))->count();
        $breakdown = (clone $participantQuery)->select(['category', 'trip'])->selectRaw('count(*) as total')->groupBy('category', 'trip')->get();
        $manual = DB::table('documents')->where('ai_status', 'manual_review')->where('type', 'transfer_proof')
            ->whereIn('registration_id', (clone $active)->select('id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('document_reviews')
                ->whereColumn('document_id', 'documents.id')->whereColumn('document_version', 'documents.version')->where('checked', true))->count();

        return Inertia::render('admin/dashboard', [
            'position' => $position,
            'totals' => [
                'eligible' => $eligibleCount, 'registered' => $registered, 'unregistered' => $eligibleCount - $registered,
                'allocated' => (int) $eligible->sum('allocation'), 'reported' => (int) (clone $active)->sum('payable_total'),
                'manual' => $manual,
            ],
            'breakdown' => $breakdown,
        ]);
    }
}
