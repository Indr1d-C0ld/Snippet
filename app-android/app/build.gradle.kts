plugins {
  alias(libs.plugins.android.application)
  alias(libs.plugins.compose.compiler)
}

// L'indirizzo proposto al primo avvio. Nel repository e' vuoto: chi compila per
// se' lo passa con la variabile SNIPPET_SERVER (vedi compila.sh e README.md).
val serverPredefinito: String = providers.environmentVariable("SNIPPET_SERVER").getOrElse("")

android {
  namespace = "io.github.indr1dc0ld.snippet"
  // la piattaforma si chiama android-37.0: "compileSdk = 37" non si risolve
  compileSdk { version = release(37) { minorApiLevel = 0 } }
  defaultConfig {
    applicationId = "io.github.indr1dc0ld.snippet"
    minSdk = 28
    targetSdk = 36
    versionCode = 4
    versionName = "1.0.0"
    buildConfigField("String", "SERVER", "\"${serverPredefinito.replace("\\", "").replace("\"", "")}\"")
  }

  buildTypes {
    release {
      isMinifyEnabled = true
      isShrinkResources = true
      proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
    }
  }
  compileOptions {
    sourceCompatibility = JavaVersion.VERSION_17
    targetCompatibility = JavaVersion.VERSION_17
  }
  buildFeatures {
    compose = true
    aidl = false
    buildConfig = true
    shaders = false
  }
  packaging {
    resources {
      excludes += "/META-INF/{AL2.0,LGPL2.1}"
    }
  }
}

kotlin {
  jvmToolchain(21)
}

dependencies {
  implementation(platform(libs.androidx.compose.bom))
  implementation(libs.androidx.core.ktx)
  implementation(libs.androidx.lifecycle.runtime.ktx)
  implementation(libs.androidx.activity.compose)
  implementation(libs.androidx.lifecycle.runtime.compose)
  implementation(libs.androidx.lifecycle.viewmodel.compose)
  implementation(libs.androidx.compose.ui)
  implementation(libs.androidx.compose.material3)
  implementation(libs.androidx.work)      // invio delle voci in attesa
  implementation(libs.androidx.biometric)   // blocco con impronta, volto o PIN
  implementation(libs.androidx.fragment)
  implementation(libs.okhttp)
  testImplementation(libs.junit)
}
