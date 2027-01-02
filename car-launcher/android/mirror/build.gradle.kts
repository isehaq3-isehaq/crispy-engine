plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

val runNumber = (System.getenv("GITHUB_RUN_NUMBER") ?: "1").toInt()

// تطبيق الهاتف: يرسل شاشة الهاتف وصوته إلى اللانشر عبر الواي فاي، ويستقبل اللمس
android {
    namespace = "com.carlauncher.mirror"
    compileSdk = 34
    defaultConfig {
        applicationId = "com.carlauncher.mirror"
        minSdk = 29
        targetSdk = 34
        versionCode = runNumber
        versionName = "1.0.$runNumber"
    }
    signingConfigs {
        create("app") {
            storeFile = file("../keystore/carlauncher.jks")
            storePassword = "carlauncher"
            keyAlias = "carlauncher"
            keyPassword = "carlauncher"
        }
    }
    buildTypes {
        getByName("release") { isMinifyEnabled = false; signingConfig = signingConfigs.getByName("app") }
        getByName("debug") { signingConfig = signingConfigs.getByName("app") }
    }
    compileOptions { sourceCompatibility = JavaVersion.VERSION_17; targetCompatibility = JavaVersion.VERSION_17 }
    kotlinOptions { jvmTarget = "17" }
    lint { checkReleaseBuilds = false; abortOnError = false }
}

dependencies {
    implementation("androidx.core:core-ktx:1.13.1")
}
