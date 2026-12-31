<?php

use App\Services\Cv\CvDocument;

test('a description that lost its line breaks is split into separate points', function () {
    $cv = CvDocument::normalize(['work_experience' => [[
        'company' => 'Acme',
        'title' => 'Engineer',
        'description' => 'Designed a messaging system in Node.js for high-volume work. Reviewed code for 5 engineers. Wrote API docs, e.g. for onboarding.',
    ]]]);

    expect($cv['work_experience'][0]['bullets'])->toBe([
        'Designed a messaging system in Node.js for high-volume work.',
        'Reviewed code for 5 engineers.',
        'Wrote API docs, e.g. for onboarding.',
    ]);
});

test('bullets keep their order and lose their markers', function () {
    expect(CvDocument::splitBullets("• Built the API\n- Ran the migration\n3. Led the team"))
        ->toBe(['Built the API', 'Ran the migration', 'Led the team']);
});

test('older link fields and newer links end up in one list without repeats', function () {
    $cv = CvDocument::normalize([
        'linkedin' => 'linkedin.com/in/ada',
        'links' => [['label' => 'LinkedIn', 'value' => 'linkedin.com/in/ada'], ['label' => 'Blog', 'value' => 'ada.dev']],
    ]);

    expect($cv['links'])->toBe([
        ['label' => 'LinkedIn', 'value' => 'linkedin.com/in/ada'],
        ['label' => 'Blog', 'value' => 'ada.dev'],
    ]);
});

test('education, projects and certifications survive being saved and read again', function () {
    $cv = [
        'education' => [['degree' => 'BEng', 'institution' => 'UNILAG', 'year' => '2024', 'gpa' => '']],
        'projects' => [['name' => 'Ledger', 'description' => 'A payments ledger', 'url' => 'ledger.dev']],
        'certifications' => ['AWS Solutions Architect'],
    ];
    $again = CvDocument::normalize(CvDocument::toStored($cv));

    expect($again['education'])->toBe($cv['education'])
        ->and($again['projects'])->toBe($cv['projects'])
        ->and($again['certifications'])->toBe($cv['certifications']);
});
