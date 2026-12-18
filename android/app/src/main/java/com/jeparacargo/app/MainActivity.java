package com.jeparacargo.app;

import android.os.Bundle;
import android.view.View;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsCompat;
import androidx.core.view.WindowInsetsControllerCompat;
import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {
    @Override
    public void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        hideAndroidNavigationBar();
    }

    @Override
    public void onResume() {
        super.onResume();
        hideAndroidNavigationBar();

        // Terapkan ulang setelah plugin WebView/StatusBar selesai inisialisasi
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
     * namun tetap menampilkan status bar atas (jam, baterai, notifikasi).
     */
    private void hideAndroidNavigationBar() {
        View decorView = getWindow().getDecorView();
        WindowInsetsControllerCompat windowInsetsController =
                WindowCompat.getInsetsController(getWindow(), decorView);

        if (windowInsetsController != null) {
            windowInsetsController.setSystemBarsBehavior(
                    WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
            );
            windowInsetsController.hide(WindowInsetsCompat.Type.navigationBars());
            windowInsetsController.show(WindowInsetsCompat.Type.statusBars());
        }
    }
}

