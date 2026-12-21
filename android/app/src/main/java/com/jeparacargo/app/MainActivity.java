package com.jeparacargo.app;

import android.os.Build;
import android.os.Bundle;
import android.view.View;
import android.view.WindowManager;
import android.webkit.WebView;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsCompat;
import androidx.core.view.WindowInsetsControllerCompat;
import com.getcapacitor.BridgeActivity;
import com.getcapacitor.WebViewListener;

public class MainActivity extends BridgeActivity {
    @Override
    public void onCreate(Bundle savedInstanceState) {
        registerPlugin(ScreenLockPlugin.class);
        super.onCreate(savedInstanceState);

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            WindowManager.LayoutParams lp = getWindow().getAttributes();
            lp.layoutInDisplayCutoutMode = Build.VERSION.SDK_INT >= Build.VERSION_CODES.R
                    ? WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_ALWAYS
                    : WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_SHORT_EDGES;
            getWindow().setAttributes(lp);
        }

        View decorView = getWindow().getDecorView();

        // Jalankan setelah queue SystemBars.initSystemBars() di BridgeActivity selesai
        hideAndroidNavigationBar();
        decorView.post(this::hideAndroidNavigationBar);
        decorView.postDelayed(this::hideAndroidNavigationBar, 300);

        // Pastikan tetap tersembunyi setiap kali halaman WebView dimuat (termasuk saat StatusBar plugin dipanggil dari JS)
        if (getBridge() != null) {
            getBridge().addWebViewListener(new WebViewListener() {
                @Override
                public void onPageCommitVisible(WebView view, String url) {
                    hideAndroidNavigationBar();
                    decorView.postDelayed(MainActivity.this::hideAndroidNavigationBar, 150);
                }

                @Override
                public void onPageLoaded(WebView webView) {
                    hideAndroidNavigationBar();
                    decorView.postDelayed(MainActivity.this::hideAndroidNavigationBar, 150);
                }
            });
        }

        // Tangkap perubahan System UI (misal dari StatusBar.setOverlaysWebView) dan sembunyikan ulang navigation bar
        decorView.setOnSystemUiVisibilityChangeListener(visibility -> {
            if ((visibility & View.SYSTEM_UI_FLAG_HIDE_NAVIGATION) == 0) {
                decorView.postDelayed(this::hideAndroidNavigationBar, 80);
            }
        });
    }

    @Override
    public void onResume() {
        super.onResume();
        hideAndroidNavigationBar();

        View decorView = getWindow().getDecorView();
        decorView.postDelayed(this::hideAndroidNavigationBar, 150);
    }

    @Override
    public void onWindowFocusChanged(boolean hasFocus) {
        super.onWindowFocusChanged(hasFocus);
        if (hasFocus) {
            hideAndroidNavigationBar();
            getWindow().getDecorView().postDelayed(this::hideAndroidNavigationBar, 100);
        }
    }

    /**
     * Sembunyikan navigasi bawah Android (Home/Back/Recent) secara persisten
     * tanpa memaksa status bar atas tampil kembali saat mode scanner fullscreen aktif.
     */
    @SuppressWarnings("deprecation")
    private void hideAndroidNavigationBar() {
        View decorView = getWindow().getDecorView();
        WindowInsetsControllerCompat windowInsetsController =
                WindowCompat.getInsetsController(getWindow(), decorView);

        if (windowInsetsController != null) {
            windowInsetsController.setSystemBarsBehavior(
                    WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
            );
            windowInsetsController.hide(WindowInsetsCompat.Type.navigationBars());
        }

        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) {
            int flags = decorView.getSystemUiVisibility()
                    | View.SYSTEM_UI_FLAG_HIDE_NAVIGATION
                    | View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY;
            decorView.setSystemUiVisibility(flags);
        }
    }
}

