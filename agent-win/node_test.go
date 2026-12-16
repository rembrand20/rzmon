package main

import (
	"crypto/aes"
	"crypto/cipher"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"
)

// fakeNode: een nep-RzSense die een versleuteld rapport aanneemt ("ok"), stand-by is ("503") of weg ("weg")
type fakeNode struct {
	mu    sync.Mutex
	mode  string
	calls int
	srv   *httptest.Server
}

func newFakeNode(t *testing.T, key, mode string) *fakeNode {
	f := &fakeNode{mode: mode}
	f.srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		f.mu.Lock()
		f.calls++
		m := f.mode
		f.mu.Unlock()
		if m != "ok" {
			w.WriteHeader(503)
			_, _ = w.Write([]byte(`{"error":"reserve stand-by"}`))
			return
		}
		b, _ := io.ReadAll(r.Body)
		var in struct {
			N string `json:"n"`
		}
		_ = json.Unmarshal(b, &in)
		_, _ = w.Write(sealReplyForTest(t, key, in.N, []byte(`{"ok":true}`)))
	}))
	t.Cleanup(f.srv.Close)
	return f
}

func (f *fakeNode) set(mode string) {
	f.mu.Lock()
	f.mode, f.calls = mode, 0
	f.mu.Unlock()
	if mode == "weg" {
		f.srv.Close()
	}
}

func (f *fakeNode) n() int {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.calls
}

// sealReplyForTest: een antwoord zoals RzSense het maakt (rzenc1r, met de nonce van het verzoek)
func sealReplyForTest(t *testing.T, key, rn string, plain []byte) []byte {
	ke, _ := sub(key, "enc")
	km, _ := sub(key, "mac")
	encKey, _ := hex.DecodeString(ke)
	ivHex := randHex(16)
	iv, _ := hex.DecodeString(ivHex)
	block, err := aes.NewCipher(encKey)
	if err != nil {
		t.Fatal(err)
	}
	data := pkcs7Pad(append([]byte(nil), plain...))
	cipher.NewCBCEncrypter(block, iv).CryptBlocks(data, data)
	d := base64.StdEncoding.EncodeToString(data)
	ts := time.Now().Unix()
	m, _ := hmacHex(km, fmt.Sprintf("rzenc1r|%d|%s|%s|%s", ts, rn, ivHex, d))
	return []byte(fmt.Sprintf(`{"rzenc":1,"t":%d,"rn":"%s","iv":"%s","d":"%s","m":"%s"}`, ts, rn, ivHex, d, m))
}

func TestActiveNodeFollow(t *testing.T) {
	t.Setenv("RZSENSE_DATA", t.TempDir())
	key := strings.Repeat("ab", 32)
	hoofd := newFakeNode(t, key, "weg")
	rsv := newFakeNode(t, key, "503")
	c := &Config{URL: hoofd.srv.URL, Key: key, extra: map[string]string{}}
	setReserve(rsv.srv.URL, "-")
	setReserveAfter(1)
	hoofd.set("weg")
	send := func() error { _, _, err := sealedCall(c, "agent", []byte(`{}`), nil, 5*time.Second); return err }

	// 1. De hoofdserver is weg, de reserve nog stand-by: niets afgeleverd, geen wissel
	if err := send(); err == nil || activeNode() != "primary" {
		t.Fatalf("stand-by hoort niets aan te nemen: %v, node %s", err, activeNode())
	}
	// 2. De reserve neemt het over: hij is nu de actieve node
	rsv.set("ok")
	if err := send(); err != nil || activeNode() != "reserve" || reserveInfo(c)["node"] != "reserve" {
		t.Fatalf("overnemen: %v, node %s", err, activeNode())
	}
	// 3. De hoofdserver is er weer: de agent blijft bij de reserve en probeert de hoofdserver niet eerst
	hoofd2 := newFakeNode(t, key, "ok")
	c.URL = hoofd2.srv.URL
	if err := send(); err != nil || hoofd2.n() != 0 || rsv.n() != 2 || activeNode() != "reserve" {
		t.Fatalf("bij de reserve blijven: %v, hoofdserver %d keer, node %s", err, hoofd2.n(), activeNode())
	}
	// 4. De reserve is even weg en de hoofdserver weigert nog (de reserve is voor hem actief): bewaren, bij de reserve blijven
	hoofd2.set("503")
	rsv.set("503")
	if err := send(); err == nil || activeNode() != "reserve" || rsv.n() != 1 || hoofd2.n() != 1 {
		t.Fatalf("geen van beide neemt aan: %v, node %s, reserve %d, hoofd %d", err, activeNode(), rsv.n(), hoofd2.n())
	}
	// 5. De reserve geeft terug (stand-by, 503) en de hoofdserver neemt weer aan: terug naar de hoofdserver
	hoofd2.set("ok")
	if err := send(); err != nil || activeNode() != "primary" || hoofd2.n() != 1 {
		t.Fatalf("teruggaan: %v, node %s", err, activeNode())
	}
}

// 0.56.0: een weigering (403) met de reden uit de kopregel van RzSense, en of het de Standby was
func TestDenyReasonStandby(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("X-RzSense-Reason", "Geweigerd: nieuw IP-adres 10.0.0.9 (bekend: 192.168.2.10)")
		w.Header().Set("X-RzSense-Node", "standby")
		w.WriteHeader(403)
		_, _ = io.WriteString(w, `{"error":"Geweigerd: nieuw IP-adres 10.0.0.9 (bekend: 192.168.2.10)"}`)
	}))
	defer srv.Close()
	r, err := call(srv.URL, "", "POST", "agent", []byte("x"), nil, 5*time.Second)
	if err != nil {
		t.Fatal(err)
	}
	if got := denyText(r); got != "de Standby weigerde: nieuw IP-adres 10.0.0.9 (bekend: 192.168.2.10)" {
		t.Fatalf("denyText = %q", got)
	}
	// een oudere RzSense: alleen de fout in het antwoord
	old := &resp{Code: 403, Body: []byte(`{"error":"Geweigerd: onbekende sleutel"}`)}
	if got := denyText(old); got != "geweigerd: onbekende sleutel" {
		t.Fatalf("denyText (oud) = %q", got)
	}
}
