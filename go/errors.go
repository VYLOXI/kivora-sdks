package kivora

import (
	"errors"
	"fmt"
	"net/http"
	"strconv"
	"time"
)

// Sentinel errors for use with errors.Is.
var (
	ErrBadRequest          = errors.New("kivora: bad request")
	ErrAuthentication      = errors.New("kivora: authentication failed")
	ErrInsufficientBalance = errors.New("kivora: insufficient balance")
	ErrBudgetExceeded      = errors.New("kivora: budget exceeded")
	ErrPermissionDenied    = errors.New("kivora: permission denied")
	ErrNotFound            = errors.New("kivora: not found")
	ErrConflict            = errors.New("kivora: conflict")
	ErrRateLimit           = errors.New("kivora: rate limited")
	ErrServer              = errors.New("kivora: server error")
	ErrMissingAPIKey       = errors.New("kivora: no API key: set KIVORA_API_KEY or use WithAPIKey")
)

// APIError is an error answer from the API.
type APIError struct {
	Status    int
	Code      string
	Type      string
	Message   string
	RequestID string
	// Retryable is the API's own hint, nil when absent.
	Retryable *bool
	Headers   http.Header
	Body      []byte
}

func (e *APIError) Error() string {
	code := e.Code
	if code == "" {
		code = "error"
	}
	s := fmt.Sprintf("kivora: %d %s: %s", e.Status, code, e.Message)
	if e.RequestID != "" {
		s += " (request " + e.RequestID + ")"
	}
	return s
}

func (e *APIError) kind() error {
	switch {
	case e.Status == 400:
		return ErrBadRequest
	case e.Status == 401:
		return ErrAuthentication
	case e.Status == 402 && e.Code == "insufficient_balance":
		return ErrInsufficientBalance
	case e.Status == 402:
		return ErrBudgetExceeded
	case e.Status == 403:
		return ErrPermissionDenied
	case e.Status == 404:
		return ErrNotFound
	case e.Status == 409:
		return ErrConflict
	case e.Status == 429:
		return ErrRateLimit
	case e.Status >= 500:
		return ErrServer
	}
	return nil
}

// Is lets errors.Is(err, kivora.ErrRateLimit) and friends work.
func (e *APIError) Is(target error) bool {
	k := e.kind()
	return k != nil && k == target
}

// RetryAfter is the Retry-After header, zero when absent.
func (e *APIError) RetryAfter() time.Duration {
	return parseRetryAfter(e.Headers.Get("Retry-After"))
}

func parseRetryAfter(v string) time.Duration {
	if v == "" {
		return 0
	}
	if f, err := strconv.ParseFloat(v, 64); err == nil && f >= 0 {
		return time.Duration(f * float64(time.Second))
	}
	if t, err := http.ParseTime(v); err == nil {
		if d := time.Until(t); d > 0 {
			return d
		}
	}
	return 0
}

func (e *APIError) shouldRetry() bool {
	switch e.Code {
	case "free_limit_reached", "insufficient_balance", "budget_exceeded", "idempotency_conflict":
		return false
	}
	if e.Retryable != nil {
		return *e.Retryable
	}
	switch e.Status {
	case 408, 429, 500, 502, 503, 504:
		return true
	}
	return false
}

// ConnectionError means the request never got an HTTP answer.
type ConnectionError struct {
	Err error
}

func (e *ConnectionError) Error() string { return "kivora: connection error: " + e.Err.Error() }
func (e *ConnectionError) Unwrap() error { return e.Err }

// StreamError is an error event, or garbage, inside a stream.
type StreamError struct {
	Message   string
	Code      string
	RequestID string
}

func (e *StreamError) Error() string { return "kivora: stream error: " + e.Message }

// IsInsufficientBalance reports a 402 insufficient_balance.
func IsInsufficientBalance(err error) bool { return errors.Is(err, ErrInsufficientBalance) }

// IsRateLimit reports a 429.
func IsRateLimit(err error) bool { return errors.Is(err, ErrRateLimit) }

// IsAuthentication reports a 401.
func IsAuthentication(err error) bool { return errors.Is(err, ErrAuthentication) }

// AsAPIError extracts the *APIError, if any.
func AsAPIError(err error) (*APIError, bool) {
	var e *APIError
	if errors.As(err, &e) {
		return e, true
	}
	return nil, false
}

// RequestIDOf returns the request id carried by an error, "" if none.
func RequestIDOf(err error) string {
	if e, ok := AsAPIError(err); ok {
		return e.RequestID
	}
	var s *StreamError
	if errors.As(err, &s) {
		return s.RequestID
	}
	return ""
}
