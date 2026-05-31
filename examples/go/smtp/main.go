package main

import (
	"crypto/rand"
	"crypto/tls"
	"encoding/hex"
	"fmt"
	"log"
	"mime"
	"net"
	"net/mail"
	"net/smtp"
	"os"
	"strconv"
	"strings"
	"time"
)

// Send a plain-text email through SMTP with the Go standard library.
//
// Defaults target the local Postfix listener on the yamails origin host:
// SMTP_HOST=127.0.0.1 SMTP_PORT=25 SMTP_ENCRYPTION=none
//
// For an external relay, use STARTTLS and authentication:
// SMTP_HOST=smtp.example.com SMTP_PORT=587 SMTP_ENCRYPTION=starttls
// SMTP_USERNAME=... SMTP_PASSWORD=...

func main() {
	cfg := smtpConfig{
		host:              envString("SMTP_HOST", "127.0.0.1"),
		port:              envInt("SMTP_PORT", 25),
		encryption:        strings.ToLower(envString("SMTP_ENCRYPTION", "none")),
		ehloDomain:        envString("SMTP_EHLO_DOMAIN", "localhost"),
		username:          os.Getenv("SMTP_USERNAME"),
		password:          os.Getenv("SMTP_PASSWORD"),
		allowInsecureAuth: envBool("SMTP_ALLOW_INSECURE_AUTH", false),
		allowInsecureTLS:  envBool("SMTP_ALLOW_INSECURE_TLS", false),
	}

	from := mustEmail(envString("MAIL_FROM", "web@example.com"), "MAIL_FROM")
	to := mustEmail(requiredEnv("MAIL_TO"), "MAIL_TO")
	subject := headerValue(envString("MAIL_SUBJECT", "Go SMTP test"), "MAIL_SUBJECT")
	body := envString("MAIL_BODY", "Hello from Go SMTP.\n")
	message := buildMessage(from, []string{to}, subject, body)

	if err := sendSMTP(cfg, from, []string{to}, message); err != nil {
		log.Fatal(err)
	}
	fmt.Printf("Queued email through SMTP: server=%s:%d from=%s to=%s\n", cfg.host, cfg.port, from, to)
}

type smtpConfig struct {
	host              string
	port              int
	encryption        string
	ehloDomain        string
	username          string
	password          string
	allowInsecureAuth bool
	allowInsecureTLS  bool
}

func sendSMTP(cfg smtpConfig, from string, to []string, message []byte) error {
	address := net.JoinHostPort(cfg.host, strconv.Itoa(cfg.port))
	tlsConfig := &tls.Config{
		ServerName:         cfg.host,
		InsecureSkipVerify: cfg.allowInsecureTLS,
	}

	var client *smtp.Client
	switch cfg.encryption {
	case "none":
		conn, err := net.DialTimeout("tcp", address, 20*time.Second)
		if err != nil {
			return fmt.Errorf("connect SMTP: %w", err)
		}
		client, err = smtp.NewClient(conn, cfg.host)
		if err != nil {
			_ = conn.Close()
			return fmt.Errorf("new SMTP client: %w", err)
		}
	case "ssl":
		conn, err := tls.DialWithDialer(&net.Dialer{Timeout: 20 * time.Second}, "tcp", address, tlsConfig)
		if err != nil {
			return fmt.Errorf("connect implicit TLS SMTP: %w", err)
		}
		client, err = smtp.NewClient(conn, cfg.host)
		if err != nil {
			_ = conn.Close()
			return fmt.Errorf("new SMTP client: %w", err)
		}
	case "starttls":
		conn, err := net.DialTimeout("tcp", address, 20*time.Second)
		if err != nil {
			return fmt.Errorf("connect SMTP: %w", err)
		}
		client, err = smtp.NewClient(conn, cfg.host)
		if err != nil {
			_ = conn.Close()
			return fmt.Errorf("new SMTP client: %w", err)
		}
	default:
		return fmt.Errorf("SMTP_ENCRYPTION must be one of: none, starttls, ssl")
	}
	defer client.Close()

	if err := client.Hello(cfg.ehloDomain); err != nil {
		return fmt.Errorf("EHLO failed: %w", err)
	}

	if cfg.encryption == "starttls" {
		if ok, _ := client.Extension("STARTTLS"); !ok {
			return fmt.Errorf("SMTP server does not advertise STARTTLS")
		}
		if err := client.StartTLS(tlsConfig); err != nil {
			return fmt.Errorf("STARTTLS failed: %w", err)
		}
	}

	if cfg.username != "" || cfg.password != "" {
		if cfg.username == "" || cfg.password == "" {
			return fmt.Errorf("SMTP_USERNAME and SMTP_PASSWORD must be set together")
		}
		if cfg.encryption == "none" && !cfg.allowInsecureAuth && !isLocalhost(cfg.host) {
			return fmt.Errorf("refusing SMTP AUTH without TLS; use STARTTLS/SSL or set SMTP_ALLOW_INSECURE_AUTH=1")
		}
		auth := smtp.PlainAuth("", cfg.username, cfg.password, cfg.host)
		if err := client.Auth(auth); err != nil {
			return fmt.Errorf("SMTP AUTH failed: %w", err)
		}
	}

	if err := client.Mail(from); err != nil {
		return fmt.Errorf("MAIL FROM failed: %w", err)
	}
	for _, recipient := range to {
		if err := client.Rcpt(recipient); err != nil {
			return fmt.Errorf("RCPT TO %s failed: %w", recipient, err)
		}
	}
	writer, err := client.Data()
	if err != nil {
		return fmt.Errorf("DATA failed: %w", err)
	}
	if _, err := writer.Write(message); err != nil {
		_ = writer.Close()
		return fmt.Errorf("write message failed: %w", err)
	}
	if err := writer.Close(); err != nil {
		return fmt.Errorf("finish DATA failed: %w", err)
	}
	if err := client.Quit(); err != nil {
		return fmt.Errorf("QUIT failed: %w", err)
	}
	return nil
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

func envInt(name string, fallback int) int {
	value := os.Getenv(name)
	if value == "" {
		return fallback
	}
	number, err := strconv.Atoi(value)
	if err != nil {
		log.Fatalf("invalid %s: %v", name, err)
	}
	return number
}

func envBool(name string, fallback bool) bool {
	value := strings.ToLower(os.Getenv(name))
	if value == "" {
		return fallback
	}
	return value == "1" || value == "true" || value == "yes" || value == "on"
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

func isLocalhost(host string) bool {
	return host == "localhost" || host == "127.0.0.1" || host == "::1"
}
