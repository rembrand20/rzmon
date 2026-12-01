package main

// 0.40.0: de wachtrij en het snelle vragen (Windows en Linux).
//
// Wachtrij (store-and-forward, zoals de bash-agent): komt een echt rapport niet aan (RzSense of het netwerk even weg),
// dan bewaart de agent de kern ervan (CPU, geheugen, schijven) in queue.jsonl in zijn datamap. Het volgende rapport neemt
// er hooguit 120 mee als "backlog"; RzSense zet ze op hun eigen tijd bij de checks. Na een aangenomen rapport gaan die
// regels weg. Hooguit 2880 regels (twee dagen bij één per minuut).
//
// Snel vragen (poll): de daemon of service vraagt elke paar seconden (RzSense zegt hoe vaak, standaard 15) met een heel
// klein, versleuteld verzoek of er iets klaarstaat: een andere testlijst, bijwerken of herstellen. Zo ja, dan meteen een
// ronde in plaats van bij de volgende minuut. Alleen naar het gewone adres, en een mislukte vraag telt nergens mee (geen
// overstap naar de reserve, geen terugval).

import (
	"bufio"
	"bytes"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"time"
)

const (
	queueMax  = 2880
	queueSend = 120
	// pollDefault: zo vaak vragen als RzSense niets zegt (seconden)
	pollDefault = 15
)

func queuePath() string { return filepath.Join(dataDir(), "queue.jsonl") }

// queueItem: de kern van een rapport, in het formaat van de wachtrij van RzSense: {t, cpu, mem, disks}
func queueItem(rep map[string]any, t time.Time) []byte {
	// Een struct, zodat "t" vooraan staat (zoals de bash-agent: regels beginnen met {"t":)
	item := struct {
		T     int64 `json:"t"`
		CPU   any   `json:"cpu,omitempty"`
		Mem   any   `json:"mem,omitempty"`
		Disks any   `json:"disks,omitempty"`
	}{T: t.Unix(), Mem: rep["mem"], Disks: rep["disks"]}
	switch c := rep["cpu"].(type) {
	case map[string]any:
		item.CPU = c["pct"]
	case float64, int:
		item.CPU = c
	}
	b, err := json.Marshal(item)
	if err != nil {
		return nil
	}
	return b
}

// queueAdd: een meting achteraan in de wachtrij (hooguit queueMax regels)
func queueAdd(item []byte) {
	if len(item) == 0 {
		return
	}
	lines := queueLines()
	lines = append(lines, string(item))
	if len(lines) > queueMax {
		lines = lines[len(lines)-queueMax:]
	}
	queueWrite(lines)
}

// queueTake: de oudste metingen voor het volgende rapport (hooguit queueSend) en hoeveel het er zijn
func queueTake() ([]json.RawMessage, int) {
	lines := queueLines()
	if len(lines) > queueSend {
		lines = lines[:queueSend]
	}
	out := make([]json.RawMessage, 0, len(lines))
	for _, l := range lines {
		out = append(out, json.RawMessage(l))
	}
	return out, len(lines)
}

// queueDrop: de eerste n regels weg (die gingen mee met een aangenomen rapport)
func queueDrop(n int) {
	if n <= 0 {
		return
	}
	lines := queueLines()
	if n >= len(lines) {
		_ = os.Remove(queuePath())
		return
	}
	queueWrite(lines[n:])
}

func queueLen() int { return len(queueLines()) }

func queueLines() []string {
	f, err := os.Open(queuePath())
	if err != nil {
		return nil
	}
	defer f.Close()
	var out []string
	sc := bufio.NewScanner(f)
	sc.Buffer(make([]byte, 64*1024), 1<<20)
	for sc.Scan() {
		l := strings.TrimSpace(sc.Text())
		// alleen wat er als meting uitziet (zoals de bash-agent: {"t":<getal>…)
		if strings.HasPrefix(l, `{"t":`) && json.Valid([]byte(l)) {
			out = append(out, l)
		}
	}
	return out
}

func queueWrite(lines []string) {
	if len(lines) == 0 {
		_ = os.Remove(queuePath())
		return
	}
	var buf bytes.Buffer
	for _, l := range lines {
		buf.WriteString(l)
		buf.WriteByte('\n')
	}
	tmp := queuePath() + ".tmp"
	if os.WriteFile(tmp, buf.Bytes(), 0o600) == nil {
		_ = os.Rename(tmp, queuePath())
	}
}

// ---------------------------------------------------------------- snel vragen

// pollEvery: hoe vaak vragen (RzSense zegt het in zijn antwoord; 0 = niet vragen)
func pollEvery() time.Duration {
	s := strings.TrimSpace(readState("poll.every"))
	if s == "" {
		return pollDefault * time.Second
	}
	n := atoiDef(s, pollDefault)
	if n <= 0 {
		return 0
	}
	if n < 5 {
		n = 5
	}
	if n > 600 {
		n = 600
	}
	return time.Duration(n) * time.Second
}

// setPollEvery: uit het antwoord op een rapport (nil = RzSense zei niets: standaard)
func setPollEvery(n *int) {
	if n == nil {
		dropState("poll.every")
		return
	}
	writeState("poll.every", fmt.Sprint(*n))
}

// pollOnce: staat er iets klaar bij RzSense? Een klein, versleuteld verzoek naar het gewone adres.
func pollOnce(c *Config, osName string) (bool, string, error) {
	if c == nil || c.Key == "" || c.URL == "" {
		return false, "", fmt.Errorf("niet gekoppeld")
	}
	plain, _ := json.Marshal(map[string]any{"poll": 1, "go": true, "os": osName, "agent_version": Version, "tests_rev": readState("tests.rev")})
	env, nonce, err := seal(plain, c.Key, time.Now())
	if err != nil {
		return false, "", err
	}
	r, err := call(c.URL, c.Pin, "POST", "agent", env, map[string]string{"X-Agent-Key": keyID(c.Key)}, 10*time.Second)
	if err != nil {
		return false, "", err
	}
	if r.Code != 200 || !isSealed(r.Body) {
		return false, "", fmt.Errorf("HTTP %d", r.Code)
	}
	out, err := openReply(r.Body, c.Key, nonce, time.Now())
	noteSeal(c.URL, err) // 0.41.0
	if err != nil {
		return false, "", err
	}
	var rep struct {
		OK  bool   `json:"ok"`
		Go  bool   `json:"go"`
		Why string `json:"why"`
	}
	if json.Unmarshal(out, &rep) != nil || !rep.OK {
		return false, "", fmt.Errorf("onverwacht antwoord")
	}
	return rep.Go, rep.Why, nil
}
