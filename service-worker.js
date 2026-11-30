self.addEventListener('push', function (event) {
  let payload = {};
  if (event.data) {
    try {
      payload = event.data.json();
    } catch (error) {
      payload = { body: event.data.text() };
    }
  }

  const title = typeof payload.title === 'string' ? payload.title : 'Visitor Management';
  const options = {
    body: typeof payload.body === 'string' ? payload.body : 'A visitor has checked in.',
    icon: '/ui_logo-removebg-preview.png',
    badge: '/ui_logo-removebg-preview.png',
    tag: typeof payload.tag === 'string' ? payload.tag : 'visitor-arrival',
    renotify: true,
    data: { url: '/admin_dashboard.php' }
  };

  event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  const targetUrl = new URL(
    event.notification.data && event.notification.data.url
      ? event.notification.data.url
      : '/admin_dashboard.php',
    self.location.origin
  ).href;

  event.waitUntil((async function () {
    const windows = await clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const client of windows) {
      if (client.url === targetUrl && 'focus' in client) {
        return client.focus();
      }
    }
    if (clients.openWindow) {
      return clients.openWindow(targetUrl);
    }
  })());
});
