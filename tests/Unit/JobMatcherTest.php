<?php

use App\Services\Cv\JobMatcher;

function requirement(array $over = []): array
{
    return $over + ['id' => 'r0', 'label' => 'Kubernetes', 'type' => 'skill', 'importance' => 'must', 'terms' => ['Kubernetes'], 'evidence' => null];
}

test('spelling variants of a tool count as the same tool', function (string $text) {
    expect((new JobMatcher)->mentions($text, ['Node.js']))->toBeTrue();
})->with(['Built in Node.js', 'Built in NodeJS', 'node js services']);

test('short names only match as written', function () {
    $matcher = new JobMatcher;

    expect($matcher->mentions('Ready to go live', ['Go']))->toBeFalse()
        ->and($matcher->mentions('Services in Go and Rust', ['Go']))->toBeTrue()
        ->and($matcher->mentions('JavaScript', ['Java']))->toBeFalse()
        ->and($matcher->mentions('C++ and Python', ['C']))->toBeFalse();
});

test('a requirement scores by how the CV shows it', function () {
    $matcher = new JobMatcher;
    $inARole = ['work_experience' => [['title' => 'Engineer', 'company' => 'A', 'bullets' => ['Ran Kubernetes clusters']]]];

    expect($matcher->score([requirement()], $inARole))->toBe(100)
        ->and($matcher->score([requirement()], ['skills' => ['Kubernetes']]))->toBe(70)
        ->and($matcher->score([requirement(['evidence' => 'EKS clusters'])], ['skills' => ['EKS clusters']]))->toBe(40)
        ->and($matcher->score([requirement()], ['skills' => ['Excel']]))->toBe(0);
});

test('must-haves count three times as much as nice-to-haves', function () {
    $requirements = [requirement(), requirement(['id' => 'r1', 'terms' => ['Kafka'], 'importance' => 'nice'])];

    expect((new JobMatcher)->score($requirements, ['summary' => 'Kafka specialist']))->toBe(25)
        ->and((new JobMatcher)->score($requirements, ['summary' => 'Kubernetes specialist']))->toBe(75);
});
