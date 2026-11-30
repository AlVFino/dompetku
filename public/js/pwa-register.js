if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
        navigator.serviceWorker.register('/service-worker.js')
            .catch(function (error) {
                console.error('Dompetku service worker registration failed:', error);
            });
    });
}
