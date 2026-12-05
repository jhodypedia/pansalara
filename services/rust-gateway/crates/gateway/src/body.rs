//! Raw body capture.
//!
//! Signature verification needs the exact bytes the client sent; re-serializing
//! a parsed JSON value would change key order and whitespace and break the HMAC.
//! This middleware reads the body once, stores it for the auth layer, and then
//! hands the same bytes on to the route handler.

use axum::body::Body;
use axum::extract::Request;
use axum::middleware::Next;
use axum::response::Response;
use http_body_util::BodyExt;

/// The raw request body, inserted into request extensions.
#[derive(Debug, Clone)]
pub struct RawBody(pub Vec<u8>);

pub async fn capture_raw_body(mut request: Request, next: Next) -> Response {
    let (parts, body) = request.into_parts();

    let bytes = match body.collect().await {
        Ok(collected) => collected.to_bytes(),
        Err(_) => bytes::Bytes::new(),
    };

    request = Request::from_parts(parts, Body::from(bytes.clone()));
    request.extensions_mut().insert(RawBody(bytes.to_vec()));

    next.run(request).await
}
