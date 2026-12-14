export function assertQuResponse(response) {
  if (!response || response.status() < 400) return;
  const status = response.status();
  const detail = status === 403
    ? 'Access was blocked before login. Ask QU to review the export runner network access and CloudFront rules.'
    : 'QU EI could not serve the export page. Check its availability before retrying.';
  throw new Error(`QU EI returned HTTP ${status}. ${detail}`);
}
