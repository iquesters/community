<?php

use Illuminate\Support\Facades\Route;
use Iquesters\Community\Http\Controllers\ApplicationAdminController;
use Iquesters\Community\Http\Controllers\ApplicationController;
use Iquesters\Community\Http\Controllers\ApplicationProofController;
use Iquesters\Community\Http\Controllers\MemberDetailsController;
use Iquesters\Community\Http\Controllers\MemberImportController;
use Iquesters\Community\Http\Controllers\MemberRecordController;
use Iquesters\Community\Http\Controllers\MembershipFormController;
use Iquesters\Community\Http\Controllers\MembershipPaymentController;
use Iquesters\Community\Http\Controllers\SchoolRecordController;
use Iquesters\Foundation\Support\Uid;

$ulid = Uid::PATTERN;

Route::middleware('web')->group(function () use ($ulid) {
    // Any signed-in user: apply for membership and follow the application.
    Route::middleware('auth')->prefix('community')->group(function () use ($ulid) {
        // Attendee pages: off with the community setting public_pages (then they go to the public site).
        Route::middleware('public.pages:community')->group(function () use ($ulid) {
            // "Membership": apply and follow the application; the member's home once approved.
            Route::get('/membership', [ApplicationController::class, 'show'])->name('community.membership');
            // Members only (others are sent to Membership).
            Route::get('/directory', [ApplicationController::class, 'directoryPage'])->name('community.directory');
            // Multiple organisations: the choice form on Membership.
            Route::get('/membership/organisations', [ApplicationController::class, 'organisationOptions'])->name('community.membership.organisations');
            Route::post('/membership/organisation', [ApplicationController::class, 'chooseOrganisation'])->name('community.membership.organisation');
            // The application form (form schema) posts here.
            Route::post('/membership', [ApplicationController::class, 'store'])->name('community.membership.apply');
            // Pay the membership on its own (commerce + payment): an order, then the pay page.
            Route::post('/membership/{uid}/pay', [MembershipPaymentController::class, 'store'])->where('uid', '[A-Za-z0-9-]+')->name('community.membership.pay');
            // A member edits their own details (their approved membership; checked in the controller).
            Route::get('/membership/details/{uid}', [MemberDetailsController::class, 'edit'])->where('uid', $ulid)->name('community.membership.details');
            Route::put('/membership/details/{uid}', [MemberDetailsController::class, 'update'])->where('uid', $ulid)->name('community.membership.details.update');
            // Old address of the apply page.
            Route::get('/apply', [ApplicationController::class, 'legacy'])->name('community.apply.show');
        });

        // The Directory table's rows, also where members use the public site (public_pages off):
        // it is in the Organisation menu there. Who sees what is checked in the controller.
        Route::get('/directory/data', [ApplicationController::class, 'directoryData'])->name('community.directory.data');
        Route::get('/directory/data/{uid}', [ApplicationController::class, 'directoryRecord'])->where('uid', $ulid)->name('community.directory.record');

        // The applicant or a platform admin (checked in the controller).
        Route::get('/proofs/{uid}', [ApplicationProofController::class, 'download'])
            ->where('uid', $ulid)
            ->name('community.proofs.download');
    });

    // Super-admins and organisation admins; each controller limits them to their organisations.
    Route::middleware(['auth', 'ensure.community.manager'])->prefix('community')->group(function () use ($ulid) {
        Route::prefix('members/import')->name('community.members.import.')->group(function () use ($ulid) {
            Route::get('/', [MemberImportController::class, 'index'])->name('index');
            Route::get('/template', [MemberImportController::class, 'template'])->name('template');
            Route::get('/organisations', [MemberImportController::class, 'organisations'])->name('organisations');
            Route::get('/{token}', [MemberImportController::class, 'show'])->where('token', $ulid)->name('show');
            Route::post('/preview', [MemberImportController::class, 'preview'])->name('preview');
            Route::post('/{token}', [MemberImportController::class, 'store'])->where('token', $ulid)->name('store');
        });

        // Member records (the admins' register), limited to the organisations managed.
        Route::get('/members/data', [MemberRecordController::class, 'data'])->name('community.members.data');
        Route::get('/members/data/{uid}', [MemberRecordController::class, 'record'])->where('uid', $ulid)->name('community.members.record');
        Route::post('/members', [MemberRecordController::class, 'store'])->name('community.members.store');
        Route::put('/members/{uid}', [MemberRecordController::class, 'update'])->where('uid', $ulid)->name('community.members.update');

        // A member's school records (Members table record section and its edit page).
        Route::prefix('members/{uid}')->where(['uid' => $ulid])->name('community.members.school.')->group(function () {
            Route::get('/school', [SchoolRecordController::class, 'section'])->name('section');
            Route::get('/school/edit', [SchoolRecordController::class, 'edit'])->name('edit');
            Route::put('/school-records', [SchoolRecordController::class, 'update'])->name('update');
        });

        // An organisation's school levels (ICSE, ISC…).
        Route::get('/school-levels', [SchoolRecordController::class, 'levelsIndex'])->name('community.school-levels.index');
        Route::get('/school-levels/{uid}', [SchoolRecordController::class, 'levelsEdit'])->where('uid', $ulid)->name('community.school-levels.edit');
        Route::put('/school-levels/{uid}', [SchoolRecordController::class, 'levelsUpdate'])->where('uid', $ulid)->name('community.school-levels.update');

        // Membership form: the organisation's kind of community and its own questions
        // (form community-category, generic table community-fields, forms community-field-add / community-field).
        Route::prefix('membership-form')->name('community.membership-form.')->controller(MembershipFormController::class)->group(function () use ($ulid) {
            Route::get('/', 'index')->name('index');
            Route::get('/{uid}', 'edit')->where('uid', $ulid)->name('edit');
            Route::put('/{uid}/category', 'category')->where('uid', $ulid)->name('category');
            Route::get('/{uid}/fields', 'fields')->where('uid', $ulid)->name('fields');
            Route::get('/{uid}/fields/{field}', 'field')->where(['uid' => $ulid, 'field' => $ulid])->name('field');
            Route::post('/{uid}/fields', 'store')->where('uid', $ulid)->name('store');
        });
        Route::put('/fields/{uid}', [MembershipFormController::class, 'update'])->where('uid', $ulid)->name('community.fields.update');
        Route::delete('/fields/{uid}', [MembershipFormController::class, 'destroy'])->where('uid', $ulid)->name('community.fields.delete');
        // Record sections: the answers to the organisation's own questions.
        Route::get('/applications/{uid}/answers', [MembershipFormController::class, 'applicationAnswers'])->where('uid', $ulid)->name('community.applications.answers');
        Route::get('/members/{uid}/answers', [MembershipFormController::class, 'memberAnswers'])->where('uid', $ulid)->name('community.members.answers');

        Route::prefix('applications')->name('community.applications.')->group(function () use ($ulid) {
            Route::get('/', [ApplicationAdminController::class, 'index'])->name('index');
            // The generic table's rows (data_url) and records, and the record's HTML sections.
            Route::get('/data', [ApplicationAdminController::class, 'data'])->name('data');
            Route::get('/data/{uid}', [ApplicationAdminController::class, 'record'])->where('uid', $ulid)->name('record');
            Route::get('/{uid}/proofs', [ApplicationAdminController::class, 'proofs'])->where('uid', $ulid)->name('proofs');
            Route::get('/{uid}/history', [ApplicationAdminController::class, 'history'])->where('uid', $ulid)->name('history');
            Route::get('/{uid}', [ApplicationAdminController::class, 'show'])->where('uid', $ulid)->name('show');
            Route::post('/{uid}/decision', [ApplicationAdminController::class, 'decide'])->where('uid', $ulid)->name('decide');
            // Options of the decision form's "Matching records".
            Route::get('/{uid}/matches', [ApplicationAdminController::class, 'matches'])->where('uid', $ulid)->name('matches');
        });
    });
});
