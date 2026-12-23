export function captureDimensions(width: number, height: number, edge: number): {width: number; height: number} {
    if (!Number.isFinite(width) || !Number.isFinite(height) || width < 160 || height < 160 || edge <= 0) {
        throw new Error("Invalid camera dimensions.");
    }
    const scale = Math.min(1, edge / Math.max(width, height));
    return {width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale))};
}

export function validatePosition(
    coords: {latitude: number; longitude: number; accuracy: number},
    timestamp: number, maxAccuracy: number, now: number,
) {
    const {latitude, longitude, accuracy} = coords;
    if (!Number.isFinite(latitude) || !Number.isFinite(longitude) || latitude < -90 || latitude > 90 ||
        longitude < -180 || longitude > 180 || !Number.isFinite(accuracy) || accuracy <= 0) {
        throw new Error("Location coordinates are invalid. Retry location capture.");
    }
    if (accuracy > maxAccuracy) {
        throw new Error(`Reported location accuracy is ±${Math.round(accuracy)} m. Get a clearer signal (limit ±${maxAccuracy} m) and try again.`);
    }
    if (!Number.isFinite(timestamp) || now - timestamp > 30000 || timestamp - now > 10000) {
        throw new Error("Location reading is stale. Capture again.");
    }
    return {latitude, longitude, accuracy_m: accuracy};
}
