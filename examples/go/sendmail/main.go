package main

import (
	"bytes"
	"crypto/rand"
	"encoding/hex"
	"fmt"
	"log"
	"mime"
	"net/mail"
	"os"
	"os/exec"
	"strings"
	"time"
)

// Send a plain-text email through the local sendmail-compatible binary.
//
// On the yamails origin host, Postfix provides /usr/sbin/sendmail. Messages submitted
// this way still pass through Postfix and OpenDKIM, so DKIM signing applies.

func main() {
	sendmailPath := envString("SENDMAIL_PATH", "/usr/sbin/sendmail")
	from := mustEmail(envString("MAIL_FROM", "web@example.com"), "MAIL_FROM")
	to := mustEmail(requiredEnv("MAIL_TO"), "MAIL_TO")
	subject := headerValue(envString("MAIL_SUBJECT", "Go sendmail test"), "MAIL_SUBJECT")
	body := envString("MAIL_BODY", "Hello from Go sendmail.\n")

	message := buildMessage(from, []string{to}, subject, body)
	cmd := exec.Command(sendmailPath, "-t", "-i", "-f", from)
	cmd.Stdin = bytes.NewReader(message)

	output, err := cmd.CombinedOutput()
	if err != nil {
		log.Fatalf("sendmail failed: %v\n%s", err, strings.TrimSpace(string(output)))
	}

	fmt.Printf("Queued email through sendmail: from=%s to=%s\n", from, to)
}

func requiredEnv(name string) string {
	value := os.Getenv(name)
	if value == "" {
		log.Fatalf("missing required env: %s", name)
	}
	return value
}

func envString(name string, fallback string) string {
	value := os.Getenv(name)
	if value == "" {
		return fallback
	}
	return value
}

func mustEmail(value string, field string) string {
	headerValue(value, field)
	address, err := mail.ParseAddress(value)
	if err != nil {
		log.Fatalf("invalid %s: %v", field, err)
	}
	return address.Address
}

func headerValue(value string, field string) string {
	if strings.ContainsAny(value, "\r\n") {
		log.Fatalf("invalid %s: header injection characters are not allowed", field)
	}
	return value
}

func buildMessage(from string, to []string, subject string, body string) []byte {
	headers := []string{
		"From: " + from,
		"To: " + strings.Join(to, ", "),
		"Subject: " + mime.BEncoding.Encode("UTF-8", subject),
		"Date: " + time.Now().Format(time.RFC1123Z),
		"Message-ID: " + messageID(from),
		"MIME-Version: 1.0",
		"Content-Type: text/plain; charset=UTF-8",
		"Content-Transfer-Encoding: 8bit",
		"",
		body,
	}
	return []byte(strings.Join(headers, "\r\n"))
}

func messageID(from string) string {
	random := make([]byte, 8)
	if _, err := rand.Read(random); err != nil {
		panic(err)
	}
	domain := "localhost"
	if at := strings.LastIndex(from, "@"); at >= 0 && at+1 < len(from) {
		domain = from[at+1:]
	}
	return fmt.Sprintf("<%s.%d@%s>", hex.EncodeToString(random), time.Now().Unix(), domain)
}
