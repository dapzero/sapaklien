self.addEventListener('push', e => {
    const data = e.data ? e.data.json() : { title: 'Sapaklien', body: 'Ada pesan baru' };
    e.waitUntil(self.registration.showNotification(data.title, {
        body: data.body,
        icon: '/logo.png',
        badge: '/logo.png',
        tag: 'sapaklien-msg',
        renotify: true
    }));
});

self.addEventListener('notificationclick', e => {
    e.notification.close();
    e.waitUntil(clients.openWindow('/chat.php'));
});
