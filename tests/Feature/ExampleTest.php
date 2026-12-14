<?php

use Illuminate\Support\Facades\DB;

test('returns a successful response', function () {
    $response = $this->get(route('home'));

    $response->assertOk();
});

test('reports database availability without exposing service details in the health response', function () {
    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);

    config(['app.debug' => false]);
    DB::shouldReceive('selectOne')->with('select 1')->once()->andThrow(new RuntimeException('Synthetic database error'));
    $this->getJson('/up')->assertStatus(500)->assertExactJson(['status' => 'down']);
});
