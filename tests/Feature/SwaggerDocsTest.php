<?php

namespace Tests\Feature;

use Tests\TestCase;

class SwaggerDocsTest extends TestCase
{
    public function test_swagger_docs_page_is_available(): void
    {
        $this->get('/docs')
            ->assertOk()
            ->assertSee('Tumbas POS API Docs')
            ->assertSee('SwaggerUIBundle');
    }

    public function test_openapi_spec_is_available(): void
    {
        $res = $this->get('/docs/openapi.json')
            ->assertOk()
            ->assertJsonPath('info.title', 'Tumbas POS API')
            ->assertJsonPath('paths./api/v1/products.get.tags.0', 'Products')
            ->assertJsonPath('paths./api/v1/transactions.post.tags.0', 'Transactions')
            ->assertJsonPath('paths./api/v1/reports/summary.get.tags.0', 'Reports')
            ->assertJsonPath('paths./api/v1/productions/calculate-preview.post.tags.0', 'Production')
            ->assertJsonPath('paths./api/v1/productions/{production_uid}.put.tags.0', 'Production')
            ->assertJsonPath('paths./api/v1/price-recommendations/cost-mappings.get.tags.0', 'Price Recommendations')
            ->assertJsonPath('paths./api/v1/price-recommendations/summary.get.tags.0', 'Price Recommendations')
            ->assertJsonPath('paths./api/v1/price-recommendations.get.tags.0', 'Price Recommendations')
            ->assertJsonPath('paths./api/v1/products/{product_uid}/price-recommendation.get.tags.0', 'Price Recommendations')
            ->assertJsonPath('paths./api/v1/products/{product_uid}/price-recommendation/apply.post.tags.0', 'Price Recommendations')
            ->assertJsonPath('components.schemas.ProductPriceRecommendation.properties.margin_mode.type', 'string')
            ->assertJsonPath('components.schemas.ProductPriceRecommendationSummaryResponse.properties.mapped_costs.type', 'object')
            ->assertJsonPath('components.schemas.ProductPriceRecommendationBulkResponse.properties.has_more.type', 'boolean')
            ->assertJsonPath('components.schemas.PricingCostMappingBoardResponse.properties.summary.type', 'object')
            ->assertJsonPath('components.schemas.ProductionOutput.properties.reject_kuantitas.type', 'number')
            ->assertJsonPath('components.schemas.ProductionOutput.properties.nilai_reject.type', 'integer')
            ->assertJsonPath('components.schemas.Production.properties.total_qty_reject.type', 'number')
            ->assertJsonPath('components.schemas.Production.properties.total_nilai_reject.type', 'integer')
            ->assertJsonPath('components.schemas.Production.properties.additional_costs.type', 'array')
            ->assertJsonPath('components.schemas.Production.properties.cash_account_uid.type', 'string')
            ->assertJsonPath('components.schemas.ProductionCreate.properties.metode_alokasi.default', 'sales_value')
            ->assertJsonPath('components.schemas.ProductionCreate.properties.cash_account_uid.type', 'string')
            ->assertJsonPath('components.schemas.ProductionAdditionalCost.properties.expense_category_uid.type', 'string')
            ->assertJsonPath('components.schemas.ProductionAdditionalCost.properties.expense_uid.type', 'string')
            ->assertJsonPath('components.schemas.ProductionAdditionalCost.properties.tipe_hitung.type', 'string')
            ->assertJsonPath('components.schemas.ProductionAdditionalCost.properties.tarif.type', 'integer')
            ->assertJsonPath('components.schemas.ProductionCreate.properties.additional_costs.items.properties.expense_category_uid.type', 'string')
            ->assertJsonPath('components.schemas.ProductionCreate.properties.additional_costs.items.properties.tipe_hitung.type', 'string')
            ->assertJsonPath('components.schemas.ProductionMaterial.properties.keterangan.type', 'string')
            ->assertJsonPath('components.schemas.ProductionCreate.properties.materials.items.properties.keterangan.type', 'string')
            ->assertJsonPath('components.schemas.ProductionPreviewResponse.properties.total_nilai_reject.type', 'integer');

        $this->assertContains(
            'sales_value',
            $res->json('components.schemas.ProductionCreate.properties.metode_alokasi.enum') ?? []
        );

        $this->assertContains(
            'per_unit',
            $res->json('components.schemas.ProductionAdditionalCost.properties.tipe_hitung.enum') ?? []
        );
    }
}
