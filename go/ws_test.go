package main

import (
	"encoding/json"
	"testing"
)

func TestSectionDiffInsertRemoveUpdate(t *testing.T) {
	mk := func(id int64, price string) poolOffer {
		return poolOffer{ID: id, Title: "Item", Raw: json.RawMessage(`{"id":` + json.Number(price).String() + `}`)}
	}
	_ = mk
	offer := func(id int64, raw string) poolOffer {
		return poolOffer{ID: id, Title: "Title " + string(rune(64+id)), Raw: json.RawMessage(raw)}
	}
	g := &wsGroup{clients: map[*wsClient]bool{}}
	c := &wsClient{send: make(chan []byte, 16)}
	c.sub = &wsSub{group: g, seed: 0, sections: map[string]bool{"hot": true}}
	pools1 := &wsPools{hot: []poolOffer{offer(1, `{"id":1,"price":10}`), offer(2, `{"id":2,"price":20}`)}}
	g.pushTo(c, pools1)
	if len(c.send) != 1 {
		t.Fatalf("snapshot msgs=%d", len(c.send))
	}
	<-c.send
	// 1 removed, 2 updated price, 3 inserted
	pools2 := &wsPools{hot: []poolOffer{offer(2, `{"id":2,"price":15}`), offer(3, `{"id":3,"price":30}`)}}
	g.pushTo(c, pools2)
	if len(c.send) != 1 {
		t.Fatalf("update msgs=%d", len(c.send))
	}
	var m struct {
		Type string `json:"type"`
		Data struct {
			Section string            `json:"section"`
			Added   []json.RawMessage `json:"added"`
			Removed []int64           `json:"removed"`
			Updated []json.RawMessage `json:"updated"`
			Order   []int64           `json:"order"`
		} `json:"data"`
	}
	json.Unmarshal(<-c.send, &m)
	if m.Type != "section_update" || m.Data.Section != "hot" || len(m.Data.Added) != 1 || len(m.Data.Removed) != 1 || m.Data.Removed[0] != 1 || len(m.Data.Updated) != 1 || len(m.Data.Order) != 2 {
		t.Fatalf("bad diff: %+v", m)
	}
	// No change -> no message
	g.pushTo(c, pools2)
	if len(c.send) != 0 {
		t.Fatalf("unchanged sent %d msgs", len(c.send))
	}
}
