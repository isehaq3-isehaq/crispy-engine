plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

val runNumber = (System.getenv("GITHUB_RUN_NUMBER") ?: "1").toInt()

android {
    namespace = "com.carlauncher.app"
    compileSdk = 34

    defaultConfig {
        applicationId = "com.carlauncher.app"
        minSdk = 23
        targetSdk = 34
        versionCode = runNumber
        versionName = "1.0.$runNumber"
    }

    // مفتاح توقيع ثابت حتى تُثبَّت التحديثات فوق النسخة القديمة بدون حذف الإعدادات
    signingConfigs {
        create("app") {
            storeFile = file("../keystore/carlauncher.jks")
            storePassword = "carlauncher"
            keyAlias = "carlauncher"
            keyPassword = "carlauncher"
        }
    }

    buildTypes {
        getByName("release") {
            isMinifyEnabled = false
            signingConfig = signingConfigs.getByName("app")
        }
        getByName("debug") {
            signingConfig = signingConfigs.getByName("app")
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions { jvmTarget = "17" }

    // واجهة اللانشر نفسها (نفس ملفات الـ PWA)
    sourceSets {
        getByName("main") { assets.srcDirs("../../web") }
    }

    lint {
        checkReleaseBuilds = false
        abortOnError = false
    }
}

dependencies {
    implementation("androidx.core:core-ktx:1.13.1")
    implementation("androidx.webkit:webkit:1.11.0")
    implementation("androidx.media3:media3-exoplayer:1.4.1")
    implementation("androidx.media3:media3-exoplayer-hls:1.4.1")
    implementation("androidx.media3:media3-ui:1.4.1")
}
