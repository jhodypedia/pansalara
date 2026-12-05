//! The API error shape, shared by every Rust service.
//!
//! Mirrors the Laravel envelope's `error` object so a client sees the same
//! contract regardless of which service produced the failure.

use axum::http::StatusCode;
use axum::response::{IntoResponse, Response};
use axum::Json;
use serde::Serialize;
use serde_json::json;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ErrorCode {
    ValidationError,
    Unauthenticated,
    Forbidden,
    NotFound,
    Conflict,
    RateLimited,
    UnsupportedCapability,
    DeviceNotConnected,
    DependencyUnavailable,
    InternalError,
}

impl ErrorCode {
    pub fn as_str(&self) -> &'static str {
        match self {
            Self::ValidationError => "VALIDATION_ERROR",
            Self::Unauthenticated => "UNAUTHENTICATED",
            Self::Forbidden => "FORBIDDEN",
            Self::NotFound => "NOT_FOUND",
            Self::Conflict => "CONFLICT",
            Self::RateLimited => "RATE_LIMITED",
            Self::UnsupportedCapability => "UNSUPPORTED_CAPABILITY",
            Self::DeviceNotConnected => "DEVICE_NOT_CONNECTED",
            Self::DependencyUnavailable => "DEPENDENCY_UNAVAILABLE",
            Self::InternalError => "INTERNAL_ERROR",
        }
    }

    pub fn status(&self) -> StatusCode {
        match self {
            Self::ValidationError | Self::UnsupportedCapability => StatusCode::UNPROCESSABLE_ENTITY,
            Self::Unauthenticated => StatusCode::UNAUTHORIZED,
            Self::Forbidden => StatusCode::FORBIDDEN,
            Self::NotFound => StatusCode::NOT_FOUND,
            Self::Conflict | Self::DeviceNotConnected => StatusCode::CONFLICT,
            Self::RateLimited => StatusCode::TOO_MANY_REQUESTS,
            Self::DependencyUnavailable => StatusCode::SERVICE_UNAVAILABLE,
            Self::InternalError => StatusCode::INTERNAL_SERVER_ERROR,
        }
    }
}

#[derive(Debug, Serialize)]
pub struct ErrorBody {
    pub success: bool,
    pub message: String,
    pub error: ErrorDetail,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub meta: Option<serde_json::Value>,
}

#[derive(Debug, Serialize)]
pub struct ErrorDetail {
    pub code: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub capability: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub limitation_ref: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub fields: Option<serde_json::Value>,
}

#[derive(Debug)]
pub struct ApiError {
    pub code: ErrorCode,
    pub message: String,
    pub detail: ErrorDetail,
    pub request_id: Option<String>,
}

impl ApiError {
    pub fn new(code: ErrorCode, message: impl Into<String>) -> Self {
        Self {
            code,
            message: message.into(),
            detail: ErrorDetail {
                code: code.as_str().to_string(),
                capability: None,
                limitation_ref: None,
                fields: None,
            },
            request_id: None,
        }
    }

    pub fn validation(message: impl Into<String>, fields: serde_json::Value) -> Self {
        let mut error = Self::new(ErrorCode::ValidationError, message);
        error.detail.fields = Some(fields);
        error
    }

    pub fn unsupported(capability: impl Into<String>, limitation_ref: impl Into<String>) -> Self {
        let capability = capability.into();
        let limitation_ref = limitation_ref.into();
        let mut error = Self::new(
            ErrorCode::UnsupportedCapability,
            format!(
                "Capability \"{}\" is not established by the official documentation (see {}).",
                capability, limitation_ref
            ),
        );
        error.detail.capability = Some(capability);
        error.detail.limitation_ref = Some(limitation_ref);
        error
    }

    pub fn unauthenticated(message: impl Into<String>) -> Self {
        Self::new(ErrorCode::Unauthenticated, message)
    }

    pub fn internal(message: impl Into<String>) -> Self {
        Self::new(ErrorCode::InternalError, message)
    }

    pub fn with_request_id(mut self, request_id: impl Into<String>) -> Self {
        self.request_id = Some(request_id.into());
        self
    }
}

impl IntoResponse for ApiError {
    fn into_response(self) -> Response {
        let status = self.code.status();
        let body = ErrorBody {
            success: false,
            message: self.message,
            error: self.detail,
            meta: self.request_id.map(|id| json!({ "request_id": id })),
        };

        (status, Json(body)).into_response()
    }
}
