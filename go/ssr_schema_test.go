package main

import (
	"strings"
	"testing"
)

func strptr(s string) *string { return &s }

func TestProductSchemaAvailabilityAndRating(t *testing.T) {
	base := ssrOffer{ID: 1, Title: "Widget", Merchant: "Store", Price: 10, Currency: "USD", URL: "https://src.promo/offer/1-widget"}

	// No feed-stated stock/rating: neither is invented.
	s := productSchema(base, nil)
	if strings.Contains(s, "availability") || strings.Contains(s, "aggregateRating") {
		t.Fatalf("invented availability/rating: %s", s)
	}
	if !strings.Contains(s, `"price":"10.00"`) || !strings.Contains(s, `"priceCurrency":"USD"`) {
		t.Fatalf("price missing: %s", s)
	}

	// Feed-stated in stock appears.
	o := base
	o.Availability = strptr("in_stock")
	if s := productSchema(o, nil); !strings.Contains(s, `"availability":"https://schema.org/InStock"`) {
		t.Fatalf("availability missing: %s", s)
	}

	// Store positive-feedback % is not product stars.
	o = base
	o.Rating = &struct {
		Label   string  `json:"label"`
		Quality float64 `json:"quality"`
		Kind    string  `json:"kind"`
		Count   int     `json:"count"`
		Reviews int     `json:"reviews"`
	}{Label: "98%", Kind: "store"}
	if s := productSchema(o, nil); strings.Contains(s, "aggregateRating") {
		t.Fatalf("store rating became aggregateRating: %s", s)
	}

	// Product rating without a real count is not rich-result valid.
	o.Rating.Label = "4.8/5"
	o.Rating.Kind = "product"
	if s := productSchema(o, nil); strings.Contains(s, "aggregateRating") {
		t.Fatalf("rating without count became aggregateRating: %s", s)
	}
	o.Rating.Count = 441
	s = productSchema(o, nil)
	if !strings.Contains(s, `"aggregateRating"`) || !strings.Contains(s, `"ratingValue":"4.8"`) || !strings.Contains(s, `"bestRating":"5"`) || !strings.Contains(s, `"ratingCount":441`) {
		t.Fatalf("product rating missing: %s", s)
	}
}

func TestProductSchemaShippingIdentifiersImage(t *testing.T) {
	o := ssrOffer{ID: 9, Title: "Console", Merchant: "Store", Price: 100, Currency: "BRL",
		URL: "https://src.promo/offer/9", Image: "https://static.palv.org/shop/x.png", Country: "BR",
		Specs: map[string]string{"GTIN": "7891234567890", "MPN": "CFI-2000", "SKU ID": "ABC-1",
			"Shipping cost": "0", "Shipping currency": "BRL", "Condition": "New"}}
	s := productSchema(o, nil)
	for _, want := range []string{`"gtin":"7891234567890"`, `"mpn":"CFI-2000"`, `"sku":"ABC-1"`,
		`"shippingDetails"`, `"addressCountry":"BR"`, `"itemCondition":"https://schema.org/NewCondition"`,
		`output=webp`} {
		if !strings.Contains(s, want) {
			t.Fatalf("missing %s in %s", want, s)
		}
	}
}
