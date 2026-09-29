<?php

namespace Tests\Feature\Suppliers;

use App\Enums\RequestStatus;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierTest extends TestCase
{
    use RefreshDatabase;

    public function test_procurement_creates_lists_and_edits_suppliers(): void
    {
        $procurement = $this->procurement();

        $created = $this->actingAs($procurement)->postJson('/api/suppliers', ['name' => 'Supplier B', 'contact_details' => 'sales@supplier-b.test'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Supplier B')
            ->assertJsonPath('data.contact_details', 'sales@supplier-b.test');
        $this->assertSame(['id', 'name', 'contact_details', 'created_at', 'updated_at'], array_keys($created->json('data')));
        $id = $created->json('data.id');

        $this->actingAs($procurement)->postJson('/api/suppliers', ['name' => 'Supplier A'])
            ->assertCreated()
            ->assertJsonPath('data.contact_details', null);

        $this->actingAs($procurement)->getJson('/api/suppliers')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Supplier A')
            ->assertJsonPath('data.1.name', 'Supplier B')
            ->assertJsonPath('meta.total', 2);

        $this->actingAs($procurement)->patchJson("/api/suppliers/$id", ['name' => 'Supplier B GmbH'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Supplier B GmbH')
            ->assertJsonPath('data.contact_details', 'sales@supplier-b.test');

        // A PATCH may clear the optional field.
        $this->actingAs($procurement)->patchJson("/api/suppliers/$id", ['contact_details' => null])
            ->assertOk()
            ->assertJsonPath('data.name', 'Supplier B GmbH')
            ->assertJsonPath('data.contact_details', null);
    }

    public function test_search_finds_a_supplier_beyond_the_first_page(): void
    {
        $procurement = $this->procurement();
        foreach (range(1, 30) as $n) {
            $this->supplier(sprintf('Alpha Supplies %02d', $n));
        }
        $zeta = $this->supplier('Zeta Office GmbH');

        // Unfiltered, Zeta sorts last and is on page 2 of 2.
        $this->actingAs($procurement)->getJson('/api/suppliers')
            ->assertOk()
            ->assertJsonCount(25, 'data')
            ->assertJsonPath('meta.total', 31)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonMissing(['name' => 'Zeta Office GmbH']);
        $this->actingAs($procurement)->getJson('/api/suppliers?page=2')
            ->assertJsonPath('data.5.name', 'Zeta Office GmbH');

        // Search: any part of the name, case-insensitive, on page 1.
        foreach (['office', 'ZETA', 'e GmbH'] as $term) {
            $this->actingAs($procurement)->getJson('/api/suppliers?search='.urlencode($term))
                ->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath('data.0.id', $zeta->id);
        }

        // Search paginates too, and page links keep the search.
        $page2 = $this->actingAs($procurement)->getJson('/api/suppliers?search=alpha&page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 30)
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.name', 'Alpha Supplies 26');
        $this->assertStringContainsString('search=alpha', $page2->json('links.prev'));

        // Blank search means no filter; wildcards match literally.
        $this->actingAs($procurement)->getJson('/api/suppliers?search=')->assertJsonPath('meta.total', 31);
        foreach (['%', '_'] as $wildcard) {
            $this->actingAs($procurement)->getJson('/api/suppliers?search='.urlencode($wildcard))->assertJsonPath('meta.total', 0);
        }
    }

    public function test_supplier_list_query_is_validated(): void
    {
        $procurement = $this->procurement();

        foreach (['search[]=a' => 'search', 'search='.str_repeat('a', 201) => 'search', 'page=0' => 'page', 'page=abc' => 'page'] as $query => $field) {
            $this->assertApiError($this->actingAs($procurement)->getJson("/api/suppliers?$query"), 422, 'VALIDATION_FAILED')
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_employees_and_managers_cannot_use_supplier_endpoints(): void
    {
        $supplier = $this->supplier();

        foreach ([$this->employee(), $this->manager()] as $user) {
            $this->assertApiError($this->actingAs($user)->getJson('/api/suppliers'), 403, 'FORBIDDEN_ROLE');
            $this->assertApiError($this->actingAs($user)->postJson('/api/suppliers', ['name' => 'X']), 403, 'FORBIDDEN_ROLE');
            // 403 even for ids that do not exist or are malformed: the role is decided first.
            foreach ([$supplier->id, 999999, 'abc'] as $id) {
                $this->assertApiError($this->actingAs($user)->patchJson("/api/suppliers/$id", ['name' => 'X']), 403, 'FORBIDDEN_ROLE');
            }
        }

        $this->assertSame('Supplier A', $supplier->fresh()->name);
        $this->assertDatabaseCount('suppliers', 1);
    }

    public function test_guests_cannot_use_supplier_endpoints(): void
    {
        $this->assertApiError($this->getJson('/api/suppliers'), 401, 'UNAUTHENTICATED');
    }

    public function test_unknown_or_malformed_supplier_id_is_404(): void
    {
        $procurement = $this->procurement();
        $supplier = $this->supplier();

        foreach (['999999', "{$supplier->id}abc", 'abc'] as $id) {
            $this->assertApiError($this->actingAs($procurement)->patchJson("/api/suppliers/$id", ['name' => 'X']), 404, 'NOT_FOUND');
        }

        $this->assertSame('Supplier A', $supplier->fresh()->name);
    }

    public function test_supplier_input_is_validated(): void
    {
        $procurement = $this->procurement();
        $supplier = $this->supplier();

        $invalid = [
            'missing name' => [[], 'name'],
            'whitespace name' => [['name' => '   '], 'name'],
            'name too long' => [['name' => str_repeat('a', 201)], 'name'],
            'name not a string' => [['name' => ['A']], 'name'],
            'contact details too long' => [['name' => 'A', 'contact_details' => str_repeat('a', 2001)], 'contact_details'],
        ];

        foreach ($invalid as $case => [$body, $field]) {
            $this->assertApiError($this->actingAs($procurement)->postJson('/api/suppliers', $body), 422, 'VALIDATION_FAILED')
                ->assertJsonValidationErrors($field);
        }

        $this->assertApiError($this->actingAs($procurement)->patchJson("/api/suppliers/{$supplier->id}", ['name' => null]), 422, 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('name');
        $this->assertApiError($this->actingAs($procurement)->patchJson("/api/suppliers/{$supplier->id}", []), 422, 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['name', 'contact_details']);

        $this->assertDatabaseCount('suppliers', 1);
        $this->assertSame('Supplier A', $supplier->fresh()->name);
    }

    public function test_renaming_a_supplier_keeps_quotation_snapshots_revision_and_request_untouched(): void
    {
        $procurement = $this->procurement();
        $supplier = $this->supplier('Supplier A');
        $request = $this->requestIn(RequestStatus::Submitted);

        $this->actingAs($procurement)->postJson("/api/requests/{$request->id}/quotations", [
            'supplier_id' => $supplier->id, 'total_amount' => '3100.00', 'currency' => 'EUR',
        ])->assertCreated();
        $before = $request->fresh();

        $this->travel(5)->seconds();
        $this->actingAs($procurement)->patchJson("/api/suppliers/{$supplier->id}", ['name' => 'Supplier A Renamed'])->assertOk();

        $this->assertDatabaseHas('quotations', ['purchase_request_id' => $request->id, 'supplier_name' => 'Supplier A']);
        $after = $request->fresh();
        $this->assertSame(1, $after->quotation_revision);
        $this->assertEquals($before->updated_at, $after->updated_at);

        $this->actingAs($procurement)->getJson("/api/requests/{$request->id}")
            ->assertJsonPath('data.quotations.0.supplier_name', 'Supplier A')
            ->assertJsonPath('data.quotation_revision', 1);
    }

    public function test_supplier_changes_are_not_business_audited(): void
    {
        $procurement = $this->procurement();

        $id = $this->actingAs($procurement)->postJson('/api/suppliers', ['name' => 'A'])->json('data.id');
        $this->actingAs($procurement)->patchJson("/api/suppliers/$id", ['name' => 'B'])->assertOk();

        $this->assertDatabaseCount('audit_entries', 0);
        $this->assertSame('B', Supplier::find($id)->name);
    }
}
