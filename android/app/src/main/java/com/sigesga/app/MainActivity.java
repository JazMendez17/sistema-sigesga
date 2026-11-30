package com.sigesga.app;

import android.Manifest;
import android.app.Activity;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.graphics.Color;
import android.location.Location;
import android.location.LocationListener;
import android.location.LocationManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.view.Gravity;
import android.view.View;
import android.view.WindowInsets;
import android.webkit.CookieManager;
import android.webkit.GeolocationPermissions;
import android.webkit.JavascriptInterface;
import android.webkit.PermissionRequest;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;
import android.widget.ImageView;
import android.widget.Toast;

import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.atomic.AtomicInteger;

public class MainActivity extends Activity {
    private static final String HOME_URL = "https://www.sigesga.com/";
    private static final String NOTIFICATION_CHANNEL_ID = "sigesga_notificaciones";
    private static final String EXTRA_TARGET_URL = "sigesga_target_url";
    private static final int FILE_CHOOSER_REQUEST_CODE = 1;
    private static final int LOCATION_PERMISSION_REQUEST_CODE = 2;
    private static final int INITIAL_PERMISSIONS_REQUEST_CODE = 3;
    private static final int NOTIFICATION_PERMISSION_REQUEST_CODE = 4;

    private final AtomicInteger notificationCounter = new AtomicInteger(100);

    private WebView webView;
    private FrameLayout splashOverlay;
    private ValueCallback<Uri[]> uploadCallback;
    private String pendingGeoOrigin;
    private GeolocationPermissions.Callback pendingGeoCallback;
    private LocationManager locationManager;
    private Location ultimaUbicacion;
    private final LocationListener locationListener = new LocationListener() {
        @Override
        public void onLocationChanged(Location location) {
            if (location != null) {
                actualizarMejorUbicacion(location);
            }
        }
    };

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        crearCanalNotificaciones();
        solicitarPermisosIniciales();
        locationManager = (LocationManager) getSystemService(LOCATION_SERVICE);
        iniciarEscuchaUbicacion();

        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(Color.parseColor("#EEF2F7"));
        root.setSystemUiVisibility(View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR);
        root.setOnApplyWindowInsetsListener((view, insets) -> {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                android.graphics.Insets systemBars = insets.getInsets(WindowInsets.Type.systemBars());
                view.setPadding(systemBars.left, systemBars.top, systemBars.right, systemBars.bottom);
                return WindowInsets.CONSUMED;
            }
            return insets;
        });

        webView = new WebView(this);
        webView.setLayerType(View.LAYER_TYPE_HARDWARE, null);
        webView.setBackgroundColor(Color.parseColor("#EEF2F7"));

        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setDatabaseEnabled(true);
        settings.setGeolocationEnabled(true);
        settings.setCacheMode(WebSettings.LOAD_DEFAULT);
        settings.setLoadsImagesAutomatically(true);
        settings.setAllowFileAccess(false);
        settings.setAllowContentAccess(true);
        settings.setMediaPlaybackRequiresUserGesture(false);
        settings.setRenderPriority(WebSettings.RenderPriority.HIGH);
        settings.setUserAgentString(settings.getUserAgentString() + " SIGESGA-APK");

        webView.addJavascriptInterface(new SigesgaNativeBridge(), "SigesgaNative");

        CookieManager cookieManager = CookieManager.getInstance();
        cookieManager.setAcceptCookie(true);
        cookieManager.setAcceptThirdPartyCookies(webView, true);

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                return openUrl(request.getUrl().toString());
            }

            @SuppressWarnings("deprecation")
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, String url) {
                return openUrl(url);
            }

            @Override
            public void onPageCommitVisible(WebView view, String url) {
                super.onPageCommitVisible(view, url);
                ocultarSplash();
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                super.onPageFinished(view, url);
                ocultarSplash();
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onGeolocationPermissionsShowPrompt(String origin, GeolocationPermissions.Callback callback) {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M
                        && checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) {
                    pendingGeoOrigin = origin;
                    pendingGeoCallback = callback;
                    requestPermissions(
                            new String[]{Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION},
                            LOCATION_PERMISSION_REQUEST_CODE
                    );
                    return;
                }
                callback.invoke(origin, true, false);
            }

            @Override
            public void onPermissionRequest(PermissionRequest request) {
                runOnUiThread(() -> request.grant(request.getResources()));
            }

            @Override
            public boolean onShowFileChooser(
                    WebView view,
                    ValueCallback<Uri[]> filePathCallback,
                    FileChooserParams fileChooserParams
            ) {
                if (uploadCallback != null) {
                    uploadCallback.onReceiveValue(null);
                }
                uploadCallback = filePathCallback;
                try {
                    startActivityForResult(fileChooserParams.createIntent(), FILE_CHOOSER_REQUEST_CODE);
                    return true;
                } catch (ActivityNotFoundException exception) {
                    uploadCallback = null;
                    filePathCallback.onReceiveValue(null);
                    Toast.makeText(MainActivity.this, R.string.file_picker_unavailable, Toast.LENGTH_SHORT).show();
                    return true;
                }
            }
        });

        // Splash limpio instantáneo con el logo de SIGESGA (sin barra de carga)
        splashOverlay = new FrameLayout(this);
        splashOverlay.setBackgroundColor(Color.parseColor("#EEF2F7"));
        ImageView logo = new ImageView(this);
        logo.setImageResource(R.drawable.sigesga_logo);
        logo.setScaleType(ImageView.ScaleType.FIT_CENTER);
        int logoSize = dpToPx(140);
        splashOverlay.addView(logo, new FrameLayout.LayoutParams(logoSize, logoSize, Gravity.CENTER));

        root.addView(webView, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT
        ));
        root.addView(splashOverlay, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT
        ));
        setContentView(root);

        String targetUrl = getIntent() != null ? getIntent().getStringExtra(EXTRA_TARGET_URL) : null;
        if (targetUrl != null && !targetUrl.isEmpty()) {
            webView.loadUrl(targetUrl);
        } else if (savedInstanceState != null) {
            webView.restoreState(savedInstanceState);
            ocultarSplash();
        } else {
            webView.loadUrl(HOME_URL);
        }
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        String targetUrl = intent != null ? intent.getStringExtra(EXTRA_TARGET_URL) : null;
        if (targetUrl != null && !targetUrl.isEmpty() && webView != null) {
            webView.loadUrl(targetUrl);
        }
    }

    private void crearCanalNotificaciones() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel channel = new NotificationChannel(
                    NOTIFICATION_CHANNEL_ID,
                    "Notificaciones SIGESGA",
                    NotificationManager.IMPORTANCE_HIGH
            );
            channel.setDescription("Avisos de servicios, cotizaciones y pagos de SIGESGA");
            channel.enableVibration(true);
            channel.setShowBadge(true);
            NotificationManager manager = getSystemService(NotificationManager.class);
            if (manager != null) {
                manager.createNotificationChannel(channel);
            }
        }
    }

    private void solicitarPermisosIniciales() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M) {
            return;
        }
        List<String> faltantes = new ArrayList<>();

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU
                && checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
            faltantes.add(Manifest.permission.POST_NOTIFICATIONS);
        }
        if (checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) {
            faltantes.add(Manifest.permission.ACCESS_FINE_LOCATION);
        }
        if (checkSelfPermission(Manifest.permission.ACCESS_COARSE_LOCATION) != PackageManager.PERMISSION_GRANTED) {
            faltantes.add(Manifest.permission.ACCESS_COARSE_LOCATION);
        }
        if (checkSelfPermission(Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            faltantes.add(Manifest.permission.CAMERA);
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            if (checkSelfPermission(Manifest.permission.READ_MEDIA_IMAGES) != PackageManager.PERMISSION_GRANTED) {
                faltantes.add(Manifest.permission.READ_MEDIA_IMAGES);
            }
        } else if (checkSelfPermission(Manifest.permission.READ_EXTERNAL_STORAGE) != PackageManager.PERMISSION_GRANTED) {
            faltantes.add(Manifest.permission.READ_EXTERNAL_STORAGE);
        }

        if (!faltantes.isEmpty()) {
            requestPermissions(faltantes.toArray(new String[0]), INITIAL_PERMISSIONS_REQUEST_CODE);
        }
    }

    private boolean tienePermisoNotificacionesInterno() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            return checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED;
        }
        return true;
    }

    private void enviarNotificacionNativa(String titulo, String mensaje, String urlDestino) {
        if (!tienePermisoNotificacionesInterno()) {
            return;
        }

        NotificationManager manager = (NotificationManager) getSystemService(NOTIFICATION_SERVICE);
        if (manager == null) {
            return;
        }

        Intent intent = new Intent(this, MainActivity.class);
        intent.setFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        if (urlDestino != null && !urlDestino.isEmpty()) {
            intent.putExtra(EXTRA_TARGET_URL, urlDestino);
        }

        int pendingFlags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            pendingFlags |= PendingIntent.FLAG_IMMUTABLE;
        }
        int notifId = notificationCounter.incrementAndGet();
        PendingIntent pendingIntent = PendingIntent.getActivity(this, notifId, intent, pendingFlags);

        Notification.Builder builder = Build.VERSION.SDK_INT >= Build.VERSION_CODES.O
                ? new Notification.Builder(this, NOTIFICATION_CHANNEL_ID)
                : new Notification.Builder(this);

        builder.setSmallIcon(R.mipmap.ic_launcher)
                .setContentTitle(titulo != null && !titulo.isEmpty() ? titulo : "SIGESGA")
                .setContentText(mensaje != null ? mensaje : "")
                .setStyle(new Notification.BigTextStyle().bigText(mensaje != null ? mensaje : ""))
                .setAutoCancel(true)
                .setContentIntent(pendingIntent);

        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) {
            builder.setPriority(Notification.PRIORITY_HIGH);
            builder.setDefaults(Notification.DEFAULT_ALL);
        }

        manager.notify(notifId, builder.build());
    }

    public class SigesgaNativeBridge {
        @JavascriptInterface
        public String obtenerUbicacion() {
            Location loc = obtenerMejorUbicacionDisponible();
            if (loc == null) {
                return "";
            }
            return "{\"lat\":" + loc.getLatitude()
                    + ",\"lng\":" + loc.getLongitude()
                    + ",\"accuracy\":" + loc.getAccuracy() + "}";
        }

        @JavascriptInterface
        public void mostrarNotificacion(String titulo, String mensaje, String urlDestino) {
            runOnUiThread(() -> enviarNotificacionNativa(titulo, mensaje, urlDestino));
        }

        @JavascriptInterface
        public boolean tienePermisoNotificaciones() {
            return tienePermisoNotificacionesInterno();
        }

        @JavascriptInterface
        public void solicitarPermisoNotificaciones() {
            runOnUiThread(() -> {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU
                        && checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
                    requestPermissions(
                            new String[]{Manifest.permission.POST_NOTIFICATIONS},
                            NOTIFICATION_PERMISSION_REQUEST_CODE
                    );
                }
            });
        }
    }

    private void ocultarSplash() {
        if (splashOverlay != null && splashOverlay.getVisibility() == View.VISIBLE) {
            splashOverlay.animate()
                    .alpha(0f)
                    .setDuration(180)
                    .withEndAction(() -> {
                        if (splashOverlay != null) {
                            splashOverlay.setVisibility(View.GONE);
                        }
                    })
                    .start();
        }
    }

    private boolean openUrl(String url) {
        Uri uri = Uri.parse(url);
        String scheme = uri.getScheme();
        String host = uri.getHost();

        if ("https".equalsIgnoreCase(scheme)
                && ("www.sigesga.com".equalsIgnoreCase(host) || "sigesga.com".equalsIgnoreCase(host))) {
            return false;
        }

        try {
            startActivity(new Intent(Intent.ACTION_VIEW, uri));
        } catch (ActivityNotFoundException exception) {
            Toast.makeText(this, R.string.link_unavailable, Toast.LENGTH_SHORT).show();
        }
        return true;
    }

    private boolean tienePermisoUbicacion() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M) {
            return true;
        }
        return checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
                || checkSelfPermission(Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED;
    }

    private void actualizarMejorUbicacion(Location nueva) {
        if (nueva == null) return;
        if (ultimaUbicacion == null) {
            ultimaUbicacion = nueva;
            return;
        }
        long diffTiempo = nueva.getTime() - ultimaUbicacion.getTime();
        if (diffTiempo > 15000 || nueva.getAccuracy() <= ultimaUbicacion.getAccuracy() + 20f) {
            ultimaUbicacion = nueva;
        }
    }

    @SuppressWarnings("MissingPermission")
    private void iniciarEscuchaUbicacion() {
        if (locationManager == null || !tienePermisoUbicacion()) {
            return;
        }
        try {
            for (String provider : locationManager.getProviders(true)) {
                Location last = locationManager.getLastKnownLocation(provider);
                if (last != null) {
                    actualizarMejorUbicacion(last);
                }
            }
            if (locationManager.isProviderEnabled(LocationManager.GPS_PROVIDER)) {
                locationManager.requestLocationUpdates(LocationManager.GPS_PROVIDER, 8000L, 3f, locationListener);
            }
            if (locationManager.isProviderEnabled(LocationManager.NETWORK_PROVIDER)) {
                locationManager.requestLocationUpdates(LocationManager.NETWORK_PROVIDER, 8000L, 5f, locationListener);
            }
        } catch (Exception ignored) {
            // Si algún proveedor no está disponible, se usa el fallback del WebView
        }
    }

    @SuppressWarnings("MissingPermission")
    private Location obtenerMejorUbicacionDisponible() {
        if (locationManager != null && tienePermisoUbicacion()) {
            try {
                for (String provider : locationManager.getProviders(true)) {
                    Location last = locationManager.getLastKnownLocation(provider);
                    if (last != null) {
                        actualizarMejorUbicacion(last);
                    }
                }
            } catch (Exception ignored) {
            }
        }
        return ultimaUbicacion;
    }

    @Override
    protected void onResume() {
        super.onResume();
        iniciarEscuchaUbicacion();
    }

    @Override
    protected void onPause() {
        super.onPause();
        if (locationManager != null) {
            try {
                locationManager.removeUpdates(locationListener);
            } catch (Exception ignored) {
            }
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (tienePermisoUbicacion()) {
            iniciarEscuchaUbicacion();
        }
        if (requestCode == LOCATION_PERMISSION_REQUEST_CODE && pendingGeoCallback != null) {
            boolean granted = grantResults.length > 0 && grantResults[0] == PackageManager.PERMISSION_GRANTED;
            pendingGeoCallback.invoke(pendingGeoOrigin, granted, false);
            pendingGeoCallback = null;
            pendingGeoOrigin = null;
        }
    }

    @Override
    protected void onSaveInstanceState(Bundle outState) {
        super.onSaveInstanceState(outState);
        if (webView != null) {
            webView.saveState(outState);
        }
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode != FILE_CHOOSER_REQUEST_CODE || uploadCallback == null) {
            return;
        }
        Uri[] results = WebChromeClient.FileChooserParams.parseResult(resultCode, data);
        uploadCallback.onReceiveValue(results);
        uploadCallback = null;
    }

    private int dpToPx(int dp) {
        return Math.round(dp * getResources().getDisplayMetrics().density);
    }

    @Override
    public void onBackPressed() {
        if (webView != null && webView.canGoBack()) {
            webView.goBack();
        } else {
            super.onBackPressed();
        }
    }

    @Override
    protected void onDestroy() {
        if (uploadCallback != null) {
            uploadCallback.onReceiveValue(null);
            uploadCallback = null;
        }
        if (webView != null) {
            webView.destroy();
            webView = null;
        }
        super.onDestroy();
    }
}
