package com.jeparacargo.app;

import android.app.Activity;
import android.app.KeyguardManager;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.hardware.biometrics.BiometricManager;
import android.hardware.biometrics.BiometricPrompt;
import android.os.Build;
import android.os.CancellationSignal;
import androidx.activity.result.ActivityResult;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.ActivityCallback;
import com.getcapacitor.annotation.CapacitorPlugin;

@CapacitorPlugin(name = "ScreenLock")
public class ScreenLockPlugin extends Plugin {

    private static final String PREFS_NAME = "jepara_cargo_screen_lock";
    private static final String KEY_CREDENTIAL = "credential_json";

    @PluginMethod
    public void isAvailable(PluginCall call) {
        KeyguardManager km = (KeyguardManager) getContext().getSystemService(Context.KEYGUARD_SERVICE);
        boolean isDeviceSecure = km != null && km.isDeviceSecure();

        JSObject ret = new JSObject();
        ret.put("available", isDeviceSecure);
        call.resolve(ret);
    }

    @PluginMethod
    public void authenticate(PluginCall call) {
        KeyguardManager km = (KeyguardManager) getContext().getSystemService(Context.KEYGUARD_SERVICE);
        if (km == null || !km.isDeviceSecure()) {
            call.reject("HP belum mengaktifkan kunci layar (PIN, Pola, atau Sidik Jari). Aktifkan terlebih dahulu di Pengaturan HP.");
            return;
        }

        String title = call.getString("title", "Verifikasi Kunci Layar");
        String subtitle = call.getString("subtitle", "Gunakan sidik jari, wajah, PIN, atau pola HP Anda");

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            getActivity().runOnUiThread(() -> {
                try {
                    BiometricPrompt.Builder builder = new BiometricPrompt.Builder(getContext())
                        .setTitle(title)
                        .setSubtitle(subtitle);

                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                        builder.setAllowedAuthenticators(
                            BiometricManager.Authenticators.BIOMETRIC_STRONG
                                | BiometricManager.Authenticators.BIOMETRIC_WEAK
                                | BiometricManager.Authenticators.DEVICE_CREDENTIAL
                        );
                    } else {
                        @SuppressWarnings("deprecation")
                        BiometricPrompt.Builder ignored = builder.setDeviceCredentialAllowed(true);
                    }

                    BiometricPrompt prompt = builder.build();
                    CancellationSignal cancellationSignal = new CancellationSignal();

                    prompt.authenticate(
                        cancellationSignal,
                        getContext().getMainExecutor(),
                        new BiometricPrompt.AuthenticationCallback() {
                            @Override
                            public void onAuthenticationSucceeded(BiometricPrompt.AuthenticationResult result) {
                                super.onAuthenticationSucceeded(result);
                                JSObject ret = new JSObject();
                                ret.put("verified", true);
                                call.resolve(ret);
                            }

                            @Override
                            public void onAuthenticationError(int errorCode, CharSequence errString) {
                                super.onAuthenticationError(errorCode, errString);
                                if (errorCode == BiometricPrompt.BIOMETRIC_ERROR_USER_CANCELED
                                    || errorCode == BiometricPrompt.BIOMETRIC_ERROR_CANCELED) {
                                    call.reject("Verifikasi kunci layar dibatalkan.");
                                    return;
                                }
                                String msg = errString != null ? errString.toString() : "Verifikasi kunci layar gagal.";
                                call.reject(msg);
                            }
                        }
                    );
                } catch (Exception e) {
                    launchKeyguardFallback(call, km, title, subtitle);
                }
            });
            return;
        }

        launchKeyguardFallback(call, km, title, subtitle);
    }

    @SuppressWarnings("deprecation")
    private void launchKeyguardFallback(PluginCall call, KeyguardManager km, String title, String subtitle) {
        Intent intent = km.createConfirmDeviceCredentialIntent(title, subtitle);
        if (intent == null) {
            call.reject("Perangkat tidak mendukung verifikasi kunci layar.");
            return;
        }
        startActivityForResult(call, intent, "handleScreenLockResult");
    }

    @ActivityCallback
    private void handleScreenLockResult(PluginCall call, ActivityResult result) {
        if (call == null) {
            return;
        }
        if (result.getResultCode() == Activity.RESULT_OK) {
            JSObject ret = new JSObject();
            ret.put("verified", true);
            call.resolve(ret);
        } else {
            call.reject("Verifikasi kunci layar dibatalkan.");
        }
    }

    @PluginMethod
    public void saveCredential(PluginCall call) {
        String payload = call.getString("payload", "");
        SharedPreferences prefs = getContext().getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        prefs.edit().putString(KEY_CREDENTIAL, payload).apply();
        call.resolve();
    }

    @PluginMethod
    public void getCredential(PluginCall call) {
        SharedPreferences prefs = getContext().getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        String payload = prefs.getString(KEY_CREDENTIAL, "");
        JSObject ret = new JSObject();
        ret.put("payload", payload);
        call.resolve(ret);
    }

    @PluginMethod
    public void clearCredential(PluginCall call) {
        SharedPreferences prefs = getContext().getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        prefs.edit().remove(KEY_CREDENTIAL).apply();
        call.resolve();
    }
}
