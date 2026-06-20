import React, { useEffect, useState } from "react";
import { useParams } from "react-router-dom";
import { toast } from "react-toastify";
import {
  formatDate,
  formatDateAndTime,
  formatNumber,
  numberToWordsCurrency
} from "../../common/SharedFunction";
import SafeHtml from "../../components/SafeHtml";
import PrintSettingModal from "../../components/model/PrintSettingModal";
import {
  DEFAULT_MESSAGE_ERROR_PERMISSION,
  PACKING_FORWARDING_CHARGE_GST,
  PACKING_FORWARDING_CHARGE_HSN_CODE,
  TRANSPORT_CHARGE__GST,
  TRANSPORT_CHARGE_HSN_CODE,
} from "../../helpers/AppConstants";
import { PAGE_ID, PERMISSION_TYPE } from "../../helpers/AppEnum";
import useCheckUserPermission from "../../hooks/useCheckUserPermission";
import { setUrlParams } from "../../services/axiosInstance";
import {
  fetchCustomForm,
  fetchprintSetting,
  IprintSetting,
  ItemDetails as OrderItemDetails
} from "../order-pdf-view/OrderPdfController";
import "./OrderPrintView.css";
import {
  fetchContactDetail,
  fetchCurrency,
  fetchOrderByForPrintIdApi,
  handleDownload
} from "./orderPrintController";

interface CustomFormField {
  id: number;
  title: string;
  data_type: number;
  display_order: number;
  required_or_not: number;
  print_or_not: number;
  product_feild_row_column: number;
  reference_column_name: string;
  data_source?: string | null;
}

interface ICurrency {
  id: number;
  short_name: string;
  name: string;
  symbol: string;
}

const OrderPrintViewV1 = () => {
  const [orderPrintById, setOrderPrintById] = useState<OrderItemDetails>();
  const [contactDetail, setContactDetail] = useState<any>();
  const [customOrderPdfViewById, setCustomOrderPdfViewById] = useState<
    CustomFormField[]
  >([]);
  const [productCustomOrderPdfViewById, setProductCustomOrderPdfViewById] =
    useState<CustomFormField[]>([]);
  const [dynamicColor, setDynamicColor] = useState("#cfcfcf");
  const [dynamicViewFormate, setDynamicViewFormate] = useState(1);
  const [dynamicTitle, setDynamicTitle] = useState("");
  const [companyState, setCompanyState] = useState("");
  const [contactState, setContactState] = useState("");
  const [printSetting, setPrintSetting] = useState<IprintSetting>();
  const [currency, setCurrency] = useState<ICurrency[]>([]);
  const [isPrintSettingShow, setIsPrintSettingShow] =
    useState(false);
  const [isOrderLoading, setIsOrderLoading] = useState(true);
  const [isCustomFormsLoading, setIsCustomFormsLoading] = useState(false);
  const [isPrintSettingLoading, setIsPrintSettingLoading] = useState(false);
  const [printDialogOpened, setPrintDialogOpened] = useState(false);
  const [isLoadingAfterUpdate, setIsLoadingAfterUpdate] = useState(false);


  const { id, MobileToken, getID, printFlag } = useParams();
  const orderIds = id?.split(',').map(id => id.trim()).filter(id => id) || [];



  useEffect(() => {
    setUrlParams({ MobileToken, getID });

    return () => {
      setUrlParams({});
    };
  }, [MobileToken, getID]);

  const setCustomOrderPdfViewByIdWrapper = (
    value: CustomFormField[] | undefined
  ) => {
    if (Array.isArray(value)) {
      setCustomOrderPdfViewById(value);
    } else {
      setCustomOrderPdfViewById([]);
    }
  };

  const setProductCustomOrderPdfViewByIdWrapper = (
    value: CustomFormField[] | undefined
  ) => {
    if (Array.isArray(value)) {
      setProductCustomOrderPdfViewById(value);
    } else {
      setProductCustomOrderPdfViewById([]);
    }
  };



  let state_id = orderPrintById?.companyDetail.state_id;
  let cart_state_id = orderPrintById?.cart.state_id;


  // useEffect(() => {
  //   if (!orderPrintById?.companyDetail.state_id && !orderPrintById?.cart.state_id) {
  //     toast.error("Please select company state");
  //     return;
  //   }
  // }, [orderPrintById]);

  const selectedCurrency =
    currency.find((curr) => curr.id === orderPrintById?.cart.currency_id)
      ?.short_name || "INR";

  const finalCurrency = selectedCurrency === "INR" ? "INR" : "USD";

  const grandTotalInWords = numberToWordsCurrency(
    orderPrintById?.cart?.grand_total ?? 0,
    finalCurrency
  );



  const gst = orderPrintById?.cart?.gst_amt ?? 0;

  const gstTotalInWords = numberToWordsCurrency(gst, finalCurrency);

  const formatFieldName = (key: string, prefix: string) => {
    return key
      .replace(prefix, "")
      .replace(/_/g, " ")
      .replace(/\b\w/g, (c) => c.toUpperCase());
  };

  const matchedCartFields: { [key: string]: string } = {};
  const sortedFields: { title: string; value: string }[] = [];

  if (orderPrintById?.cart && customOrderPdfViewById.length) {
    customOrderPdfViewById.forEach((field: CustomFormField) => {
      const key = field.reference_column_name;
      if (key in orderPrintById.cart) {
        const value = orderPrintById.cart[key];
        if (
          key.startsWith("carts_column_") &&
          value !== undefined &&
          value !== null &&
          value !== "" &&
          value !== "0" &&
          value !== "00:00:00" &&
          value !== "0000-00-00" &&
          value !== "0000-00-00 00:00:00"
        ) {
          let formattedValue = value.toString();
          if (field.data_type === 4 || field.data_type === 5) {
            try {
              formattedValue = formatDate(value.toString());
            } catch (e) {
              console.error(`Error formatting date for ${field.title}:`, e);
            }
          } else if (field.data_type === 7) {
            formattedValue = value.toString() === "1" ? "Yes" : "No";
          }
          matchedCartFields[field.title] = formattedValue;
          sortedFields.push({ title: field.title, value: formattedValue });
        }
      }
    });
  }


  const matchedProductFields: { [itemId: number]: { [key: string]: string } } =
    {};

  const getActiveRow2Fields = () => {
    const activeFieldsMap = new Map<string, CustomFormField>();
    {
      printSetting?.setting_details.product_custom_feilds &&

        productCustomOrderPdfViewById.forEach(field => {
          if (Number(field.product_feild_row_column) === 2 && Number(field.print_or_not) === 1) {
            const hasValue = orderPrintById?.items?.some(item => {
              const itemFields = matchedProductFields[item.id] || {};
              const value = itemFields[field.title];
              return value && value !== "0" && value !== "00:00:00" && value !== "0000-00-00" && value !== "";
            });

            if (hasValue) {
              activeFieldsMap.set(field.title, field);
            }
          }
        });
    }
    return Array.from(activeFieldsMap.values());
  };

  const calculateTotalColumns = () => {
    let totalCols = 5;

    const activeRow2Fields = getActiveRow2Fields();
    totalCols += activeRow2Fields.length;

    if (printSetting?.setting_details?.hsnColumn === true && orderPrintById?.cart?.gst_amt != 0) {
      totalCols += 1;
    }

    totalCols += 1;

    if (printSetting?.setting_details?.rate === true) {
      totalCols += 2;
      if (printSetting?.setting_details?.discountColumn === true) totalCols += 1;
      if (printSetting?.setting_details?.gstColumn === true && orderPrintById?.cart?.gst_amt != 0) totalCols += 1;
      totalCols += 1;
    }

    return totalCols;

  }; const totalColumns = calculateTotalColumns();

  if (orderPrintById?.items?.length && productCustomOrderPdfViewById.length) {
    orderPrintById.items.forEach((item) => {
      const itemId = item.id;
      matchedProductFields[itemId] = {};
      Object.entries(item).forEach(([key, value]) => {
        if (
          key.startsWith("products_column_") &&
          value !== undefined &&
          value !== null &&
          value !== "" &&
          value !== "0" &&
          value !== "00:00:00" &&
          value !== "0000-00-00" &&
          value !== "0000-00-00 00:00:00"
        ) {
          const matchedField = productCustomOrderPdfViewById.find(
            (field) => field.reference_column_name === key
          );
          if (matchedField) {
            let formattedValue = value.toString();
            if (matchedField.data_type === 5) {
              try {
                formattedValue = formatDateAndTime(value);
              } catch (e) {
                console.error(
                  `Error formatting date for ${matchedField.title}:`,
                  e
                );
              }
            } else if (matchedField.data_type === 7) {
              formattedValue = value.toString() === "1" ? "Yes" : "No";
            } else if (matchedField.data_type === 4) {
              try {
                formattedValue = formatDate(value);
              } catch (e) {
                console.error(
                  `Error formatting date for ${matchedField.title}:`,
                  e
                );
              }
            }
            matchedProductFields[itemId][matchedField.title] = formattedValue;
          }
        }
      });
    });
  }

  useEffect(() => {
    if (orderPrintById?.cart.type === 1) {
      setDynamicColor(
        orderPrintById.companyDetail.quotation_view_color || "#cfcfcf"
      );
      setDynamicViewFormate(
        orderPrintById.companyDetail.quotation_view_formate || 1
      )
    } else if (orderPrintById?.cart.type === 2) {
      setDynamicColor(
        orderPrintById.companyDetail.order_view_color || "#cfcfcf"
      );
      setDynamicViewFormate(
        orderPrintById.companyDetail.order_view_formate || 1
      )
    } else if (orderPrintById?.cart.type === 3) {
      setDynamicColor(
        orderPrintById.companyDetail.invoice_view_color || "#cfcfcf"
      );
      setDynamicViewFormate(
        orderPrintById.companyDetail.invoice_view_formate || 1
      )
    } else if (orderPrintById?.cart.type === 4) {
      setDynamicColor(
        orderPrintById.companyDetail.purchase_view_color || "#cfcfcf"
      );
      setDynamicViewFormate(
        orderPrintById.companyDetail.purchase_view_formate || 1
      )
    } else if (orderPrintById?.cart.type === 5) {
      setDynamicColor(
        orderPrintById.companyDetail.purchase_order_view_color || "#cfcfcf"
      );
      setDynamicViewFormate(
        orderPrintById.companyDetail.purchase_order_view_formate || 1
      )
    } else if (orderPrintById?.cart.type === 6) {
      setDynamicColor(
        orderPrintById.companyDetail.return_sales_invoice_view_color || "#cfcfcf"
      );
      setDynamicViewFormate(
        orderPrintById.companyDetail.return_sales_invoice_view_formate || 1
      )
    } else if (orderPrintById?.cart.type === 7) {
      setDynamicColor(
        orderPrintById.companyDetail.return_purchase_invoice_view_color || "#cfcfcf"
      );
      setDynamicViewFormate(
        orderPrintById.companyDetail.return_purchase_invoice_view_formate || 1
      )
    } else {
      setDynamicColor("#cfcfcf");
      setDynamicViewFormate(1)
    }
  }, [orderPrintById]);


  useEffect(() => {
    if (orderPrintById?.cart.type == 1) {

      setDynamicTitle(
        orderPrintById.companyDetail.quotation_title || "Quotation"
      );
    } else if (orderPrintById?.cart.type == 2) {
      setDynamicTitle(
        orderPrintById.companyDetail.order_title || "Sales Order"
      );
    } else if (orderPrintById?.cart.type == 3) {
      setDynamicTitle(
        orderPrintById.companyDetail.invoice_title || "Sales Invoice"
      );
    } else if (orderPrintById?.cart.type == 4) {
      setDynamicTitle(
        orderPrintById.companyDetail.purchase_title || "Purchase Invoice"
      );
    } else if (orderPrintById?.cart.type == 5) {
      setDynamicTitle(
        orderPrintById.companyDetail.purchase_order_title || "Purchase Order"
      );
    } else if (orderPrintById?.cart.type == 6) {
      setDynamicTitle(
        orderPrintById.companyDetail.return_sales_invoice_title || "Return Sales Invoice"
      );
    } else if (orderPrintById?.cart.type == 7) {
      setDynamicTitle(
        orderPrintById.companyDetail.return_purchase_invoice_title || "Return Purchase Invoice"
      );
    }
  }, [orderPrintById]);

  type GroupedItem = {
    item_hsn_code: string | number;
    item_gst: number;
    item_total: number;
  };

  const groupedItems: Record<string, GroupedItem> = (
    orderPrintById?.items ?? []
  )
    .reduce((acc: Record<string, GroupedItem>, item) => {
      const hsn = item.item_hsn_code.trim();
      const gstRate = Number(item.item_gst) || 0;

      const key = `${hsn}|||${gstRate}`;

      if (!acc[key]) {
        acc[key] = {
          item_hsn_code: hsn == '' ? 'Unknown' : hsn,
          item_gst: gstRate,
          item_total: 0,
        };
      }

      acc[key].item_total += Number(item.item_total || 0);
      return acc;
    }, {});

  const hasHsnItems = Object.keys(groupedItems).length > 0;
  const hasPackingChargeWithHsn =
    orderPrintById?.cart?.packing_forwarding_charge !== undefined &&
    orderPrintById?.cart?.packing_forwarding_charge > 0 &&
    PACKING_FORWARDING_CHARGE_HSN_CODE;
  const hasTransportChargeWithHsn =
    orderPrintById?.cart?.transport_charge !== undefined &&
    orderPrintById?.cart?.transport_charge > 0 &&
    TRANSPORT_CHARGE_HSN_CODE;
  const showGstSummary =
    orderPrintById?.cart.gst_amt != 0

  const symbolCurrency = "₹";


  useEffect(() => {
    if (!orderPrintById?.cart?.type || !dynamicViewFormate || !orderPrintById?.cart.to_customer_id) {
      return;
    }

    if (printSetting) {
      return;
    }

    if (orderPrintById && dynamicViewFormate === 1) {
      const actualFormat =
        orderPrintById.cart.type === 1 ? orderPrintById.companyDetail.quotation_view_formate :
          orderPrintById.cart.type === 2 ? orderPrintById.companyDetail.order_view_formate :
            orderPrintById.cart.type === 3 ? orderPrintById.companyDetail.invoice_view_formate :
              orderPrintById.cart.type === 4 ? orderPrintById.companyDetail.purchase_view_formate :
                orderPrintById.cart.type === 5 ? orderPrintById.companyDetail.purchase_order_view_formate :
                  orderPrintById.cart.type === 6 ? orderPrintById.companyDetail.return_sales_invoice_view_formate :
                    orderPrintById.cart.type === 7 ? orderPrintById.companyDetail.return_purchase_invoice_view_formate :
                      1;

      if (actualFormat && actualFormat !== dynamicViewFormate) {
        return;
      }
    }

    setIsPrintSettingLoading(true);

    Promise.all([
      new Promise<void>((resolve) => {
        fetchprintSetting(
          setPrintSetting,
          Number(orderPrintById.cart.type),
          dynamicViewFormate,
          MobileToken,
          getID,
        ).finally(() => resolve());
      }),
      new Promise<void>((resolve) => {
        if (Number(orderPrintById.cart.type) === 3 || Number(orderPrintById.cart.type) === 4) {
          fetchContactDetail(setContactDetail, orderPrintById?.cart.to_customer_id, MobileToken, getID).finally(() => resolve());
        } else {
          resolve();
        }
      })
    ]).then(() => {
      setIsPrintSettingLoading(false);
    }).catch(() => {
      setIsPrintSettingLoading(false);
    });

  }, [orderPrintById, dynamicViewFormate, MobileToken, getID]);

  useEffect(() => {
    setIsOrderLoading(true);

    fetchOrderByForPrintIdApi(
      Number(id),
      setOrderPrintById,
      MobileToken,
      getID
    ).then(() => {
      setIsOrderLoading(false);
    }).catch(() => {
      setIsOrderLoading(false);
    });

  }, [id, MobileToken, getID]);

  useEffect(() => {
    fetchCurrency(setCurrency);
  }, []);

  useEffect(() => {
    if (isOrderLoading || !orderPrintById?.cart?.type) return;

    setIsCustomFormsLoading(true);

    let formType = 5;
    switch (Number(orderPrintById.cart.type)) {
      case 1:
        formType = 5;
        break;
      case 2:
        formType = 6;
        break;
      case 3:
        formType = 7;
        break;
      case 4:
        formType = 8;
        break;
      case 5:
        formType = 9;
        break;
      case 6:
        formType = 10;
        break;
      case 7:
        formType = 11;
        break;
      default:
        formType = 5;
    }


    Promise.all([
      new Promise<void>((resolve) => {
        fetchCustomForm(
          formType,
          setCustomOrderPdfViewByIdWrapper as any,
          MobileToken,
          getID
        );
        setTimeout(() => resolve(), 500);
      }),
      new Promise<void>((resolve) => {
        fetchCustomForm(
          4,
          setProductCustomOrderPdfViewByIdWrapper as any,
          MobileToken,
          getID,
        );
        setTimeout(() => resolve(), 500);
      })
    ]).then(() => {
      setIsCustomFormsLoading(false);
    });

  }, [orderPrintById, MobileToken, getID]);



  useEffect(() => {
    if (
      !isOrderLoading &&
      !isCustomFormsLoading &&
      !isPrintSettingLoading &&
      orderPrintById &&
      printSetting &&
      !printDialogOpened &&
      !printFlag
    ) {
      setTimeout(() => {
        setPrintDialogOpened(true);
        window.print();
      }, 2000);
    }
  }, [isOrderLoading, isCustomFormsLoading, isPrintSettingLoading, orderPrintById, printSetting, printDialogOpened, printFlag]);

  {
    customOrderPdfViewById
      .filter(
        (field) =>
          field.print_or_not === 1 &&
          (field.data_type === 11 || field.data_type === 12) &&
          field.display_order <= 0
      )
      .map((field) => {
        const [title, value] =
          Object.entries(matchedCartFields).find(
            ([t]) => t === field.title
          ) || [];

        if (
          !value ||
          value === "00:00:00" ||
          value === null ||
          value === "0000-00-00 00:00:00" ||
          value === "0000-00-00" ||
          value === "0" ||
          value === undefined ||
          value.trim() === ""
        ) {
          return null;
        }

        if (field.data_type === 11 && printSetting?.setting_details.pageText == true) {
          return (
            <tr key={title} style={{ pageBreakBefore: "always" }}>
              <td colSpan={totalColumns} style={{ padding: "10px 5px" }}>
                <div style={{ marginTop: "6px" }}>
                  <SafeHtml htmlContent={value} />
                </div>
              </td>
            </tr>
          );
        } else if (field.data_type === 12 && printSetting?.setting_details.pageURL == true) {
          return (
            <tr
              key={title}
              style={{
                backgroundImage: `url(${value || "about:blank"})`,
                backgroundSize: "contain",
                backgroundRepeat: "no-repeat",
                backgroundPosition: "center",
                height: "calc(810px)",
                overflow: "hidden",
                pageBreakInside: "avoid",
                pageBreakBefore: "always",
                boxSizing: "border-box",
                border: "0px"
              }}
              onError={(e) => {
                console.error(`Failed to load background image: ${value}`);
              }}
            >
              <td
                colSpan={totalColumns}
                style={{
                  height: "100%",
                  padding: "10px 5px",
                  background: "transparent",
                  border: "0px"
                }}
              ></td>
            </tr>
          );
        }
        return null;
      })
  }


  const openPrintSetting = () => {
    setIsPrintSettingShow(true);
  };

  const canPdfInv = useCheckUserPermission(
    PAGE_ID.INVOICE,
    PERMISSION_TYPE.SHARE
  );
  const canPdfOrder = useCheckUserPermission(
    PAGE_ID.ORDER,
    PERMISSION_TYPE.SHARE
  );
  const canPdfQuo = useCheckUserPermission(
    PAGE_ID.QUOTATION,
    PERMISSION_TYPE.SHARE
  );
  const canPdfPurchase = useCheckUserPermission(
    PAGE_ID.PURCHASE,
    PERMISSION_TYPE.SHARE
  );

  const canPdfPurchaseOrder = useCheckUserPermission(
    PAGE_ID.PURCHASE_ORDER,
    PERMISSION_TYPE.SHARE
  );
  const canPdfReturnSalesInvoice = useCheckUserPermission(
    PAGE_ID.RETURN_SALES_INVOICE,
    PERMISSION_TYPE.SHARE
  );


  const openPdf = () => {
    const permissionMap: Record<number, boolean> = {
      1: canPdfQuo,
      2: canPdfOrder,
      3: canPdfInv,
      4: canPdfPurchase,
      5: canPdfPurchaseOrder,
      6: canPdfReturnSalesInvoice,
    };
    if (permissionMap) {
      handleDownload(id, MobileToken, getID, "downloadPdf");
    } else {
      toast.error(DEFAULT_MESSAGE_ERROR_PERMISSION);
    }
  };
  const shareWhatsapp = () => {
    const permissionMap: Record<number, boolean> = {
      1: canPdfQuo,
      2: canPdfOrder,
      3: canPdfInv,
      4: canPdfPurchase,
      5: canPdfPurchaseOrder,
      6: canPdfReturnSalesInvoice,

    };
    if (permissionMap) {
      handleDownload(id, MobileToken, getID, "shareInWhatsapp");
    } else {
      toast.error(DEFAULT_MESSAGE_ERROR_PERMISSION);
    }
  };


  let qtyCount = 0;
  orderPrintById?.items?.forEach((item) => {
    qtyCount += item?.item_qty || 0;
  });





  return isOrderLoading || isCustomFormsLoading || isPrintSettingLoading || isLoadingAfterUpdate || !orderPrintById ? (
    <p className="text-center">Loading...</p>
  ) : orderPrintById ? (
    <div
      style={{
        position: "relative",
        height: "100%",
        minHeight: "100vh",
        ...(orderPrintById?.companyDetail.watermark_in_print == 2 &&
          orderPrintById?.companyDetail.company_logo && {
          "--logo-url": `url(${orderPrintById?.companyDetail.company_logo})`,
        }),
        "--header-height": orderPrintById?.companyDetail.header_img ? "150px" : "0px",
        "--footer-height": orderPrintById?.companyDetail.footer_img ? "100px" : "0px",
      } as React.CSSProperties}
      className="watermarked-page"
    >

      <style>
        {`
    @import url('https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,100;0,200;0,300;0,400;0,500;0,600;0,700;0,800;0,900;1,100;1,200;1,300;1,400;1,500;1,600;1,700;1,800;1,900&display=swap');

    .person_name {
  word-break: break-word; 
  white-space: normal;      
  overflow-wrap: anywhere;  
}


    @media print {
      * {
        font-size: 12px !important;
      }
      .person_name {
  word-break: break-word;  
  white-space: normal;      
  overflow-wrap: anywhere;  
}

    }
  `}
      </style>


      <div className="print-table">
        <div className="content" id="content">
          <table
            className="print-table"
            style={{ backgroundColor: "transparent" }}
          >

            <thead>
              {printSetting?.setting_details.headerImage == true && orderPrintById?.companyDetail.header_img !== "" ? (
                <tr>
                  <td
                    colSpan={totalColumns}
                    style={{ padding: "0" }}
                    className="text-center"
                  >
                    <img
                      style={{ width: "99.5%", }}
                      src={orderPrintById.companyDetail.header_img}
                      alt="Company Header"
                    />
                  </td>
                </tr>
              ) : (printSetting?.setting_details.headerDetails == true && (
                <>
                  <tr>
                    <td
                      colSpan={totalColumns}
                      style={{
                        textAlign: "center",
                        border: "1px solid black",
                        textTransform: "uppercase",
                        fontWeight: "bold",
                        padding: "5px",
                        backgroundColor: `${dynamicColor}`,
                      }}
                    >
                      {orderPrintById.companyDetail.company_name}
                    </td>
                  </tr>
                  <tr>
                    <td
                      colSpan={totalColumns}
                      style={{
                        textAlign: "center",
                        border: "1px solid black",
                        padding: "5px",
                      }}
                    >
                      <b>{"Address : "}</b>
                      {orderPrintById.companyDetail.address}
                      <br />
                      <b>{"Mo. "}</b>
                      {orderPrintById.companyDetail.company_contact} {" , "}
                      <b>{"Email : "}</b>
                      {orderPrintById.companyDetail.company_email}
                      {" , "}
                      <b>{"GSTIN : "}</b>
                      {orderPrintById.companyDetail.gst_number}
                      {" , "}
                      <b>{"State : "}</b>
                      {orderPrintById.companyDetail.state_name}
                    </td>
                  </tr>
                </>))
              }
            </thead>


            <tbody>
              {customOrderPdfViewById
                .filter(
                  (field) =>
                    field.print_or_not === 1 &&
                    (field.data_type === 11 || field.data_type === 12) &&
                    field.display_order <= 0
                )
                .sort((a, b) => a.display_order - b.display_order)
                .map((field) => {
                  const [title, value] =
                    Object.entries(matchedCartFields).find(
                      ([t]) => t === field.title
                    ) || [];

                  if (
                    !value ||
                    value === "00:00:00" ||
                    value === null ||
                    value === "0000-00-00 00:00:00" ||
                    value === "0000-00-00" ||
                    value === "0" ||
                    value === undefined ||
                    value.trim() === ""
                  ) {
                    return null;
                  }

                  if (field.data_type === 11 && printSetting?.setting_details.pageText == true) {
                    return (
                      <tr key={title} style={{ pageBreakBefore: "always" }}>
                        <td colSpan={totalColumns} style={{ padding: "10px 5px" }}>
                          <div style={{ marginTop: "6px" }}>
                            <SafeHtml htmlContent={value} />
                          </div>
                        </td>
                      </tr>
                    );
                  } else if (field.data_type === 12 && printSetting?.setting_details.pageURL == true) {

                    return (
                      <tr
                        key={title}
                        style={{
                          backgroundImage: `url(${value || "about:blank"})`,
                          backgroundSize: "contain",
                          backgroundRepeat: "no-repeat",
                          backgroundPosition: "center",
                          height: "calc(810px)",
                          overflow: "hidden",
                          pageBreakInside: "avoid",
                          pageBreakBefore: "always",
                          boxSizing: "border-box",
                          border: "0px"
                        }}
                        onError={(e) => {
                          console.error(`Failed to load background image: ${value}`);
                        }}
                      >
                        <td
                          colSpan={totalColumns}
                          style={{
                            height: "100%",
                            padding: "10px 5px",
                            background: "transparent",
                            border: "0px"
                          }}
                        ></td>
                      </tr>
                    );

                  }
                  return null;
                })}
              <tr style={{ pageBreakBefore: "always" }}>
                <td
                  className="main-colspan-class text-center"
                  colSpan={totalColumns}
                  style={{ backgroundColor: `${dynamicColor}` }}
                >

                  <div style={{ display: "flex", justifyContent: "space-between" }}>
                    <p className="m-0">
                      <b>{printSetting?.setting_details.debitCredit && orderPrintById?.cart.type == 3 ? "Debit `Memo" : ""}</b>
                    </p>
                    <p className="m-0">
                      <b>{dynamicTitle}</b>
                    </p>
                    <p className="m-0">
                      {printSetting?.setting_details.orignalDuplicate && <>
                        <b>{printSetting?.setting_details.orignalDuplicate && orderPrintById?.cart.cart_number.length > 0 ? "Original" : "Draft"}</b>
                      </>}
                    </p>
                  </div>
                </td>
              </tr>
              <tr>
                <td
                  className="main-colspan-class"
                  style={{ padding: "0" }}
                  colSpan={totalColumns}
                >
                  <table
                    border={0}
                    ref={(el) => {
                      if (el) {
                        el.style.setProperty("width", "100%", "important");
                        el.style.setProperty("margin", "0", "important");
                        el.style.setProperty("border", "0px", "important");
                      }
                    }}
                  >
                    <tr>
                      <td
                        style={{
                          verticalAlign: "top ",
                          width: "70mm",
                          borderTop: "0px",
                          borderBottom: "0px",
                          borderLeft: "0px",
                          maxWidth: "70mm",
                        }}
                        className="without_price_check_customer person_name"
                      >
                        {printSetting && printSetting.setting_details.toBuyer == true ? <>
                          <span>
                            <b>TO / BUYER ,</b>
                          </span>
                          <br />
                          <span
                            className="bolde-style person_name"
                            style={{ textTransform: "uppercase" }}
                          >
                            <strong className="person_name">
                              {orderPrintById?.cart.to_customer_company_name}
                              ({orderPrintById?.cart.to_customer_name})
                              <br />
                              <span
                                style={{
                                  textTransform: "lowercase",
                                  fontWeight: "500",
                                }}
                              >
                                {orderPrintById?.cart.to_customer_phone.length > 0 && <>
                                  {"Mo. "}
                                  {orderPrintById?.cart.to_customer_phone}
                                  {" - "}
                                </>}

                                {orderPrintById?.cart.to_customer_email.length > 0 && <>
                                  {orderPrintById?.cart.to_customer_email}
                                </>}
                              </span>
                              <br />
                            </strong>
                          </span></> : ""}


                        {printSetting?.setting_details.billingAddress == true && orderPrintById?.cart.Address.length > 0 ?
                          <><span className="bolde-style">
                            <b>Billing Address:</b>
                          </span>
                            <br />
                            <span style={{ wordWrap: "break-word", width: "50px" }}>
                              {orderPrintById?.cart.Address}
                            </span>

                            <br />
                          </>
                          : ""}


                        {printSetting?.setting_details.shippingAddress == true && orderPrintById?.cart.shipping_address.length > 0 && <><span className="bolde-style">
                          <b>Shipping Address:</b>
                        </span>
                          <br />
                          <span style={{ wordWrap: "break-word", width: "50px" }}>
                            {orderPrintById?.cart.shipping_address}
                          </span>
                          <br />
                        </>}

                        {printSetting?.setting_details.gstinNo == true && orderPrintById?.cart.to_customer_gst_number.length > 0 && <><span>
                          <strong>
                            GSTIN No. :{" "}
                            <span style={{ fontWeight: "normal" }}>
                              {orderPrintById?.cart.to_customer_gst_number}
                            </span>
                          </strong>
                        </span>
                          <br />
                        </>}


                        {printSetting?.setting_details.supplyTo == true && orderPrintById?.cart.state_name.length > 0 && <> <span>
                          <strong>
                            Supply To :{" "}
                            <span style={{ fontWeight: "normal" }}>
                              {orderPrintById?.cart.state_name}
                            </span>{" "}
                          </strong>
                        </span></>}

                      </td>
                      <td
                        style={{ verticalAlign: "top", width: "63mm", maxWidth: "49%" }}
                        ref={(el) => {
                          if (el) {
                            el.style.setProperty("border", "0px", "important");
                          }
                        }}
                      >

                        {printSetting?.setting_details.orderNo == true && <><span>
                          <b>{dynamicTitle} No. : </b>
                          {orderPrintById?.cart.cart_number}
                        </span></>}

                        <br />

                        {printSetting?.setting_details.orderDateTime == true && <><span>
                          <b>{dynamicTitle} Date & Time :</b>{" "}
                          {orderPrintById?.cart.update_Date_time
                            ? formatDateAndTime(
                              orderPrintById?.cart.update_Date_time
                            )
                            : ""}
                        </span></>}

                        <hr style={{ margin: "0" }} />

                        {printSetting?.setting_details.contactPerson == true && <><span>
                          <b>Contact Person :</b>{" "}
                          {orderPrintById?.loginDetail?.username}
                        </span></>}

                        <br />

                        {printSetting?.setting_details.cart_custom_feilds&& sortedFields
                          .filter((field) =>
                            customOrderPdfViewById.some(
                              (f) =>
                                f.title === field.title &&
                                f.print_or_not === 1 &&
                                f.data_type !== 11 &&
                                f.data_type !== 12
                            )
                          )
                          .map((field) => (
                            <span key={field.title}>
                              <b>{field.title}: </b>
                              {field.value}
                              <br />
                            </span>
                          ))}
                      </td>

                    </tr>
                  </table>
                </td>
              </tr>
              <tr
                className="text-center"
                style={{ backgroundColor: `${dynamicColor}` }}
              >
                <th className="text-center">No.</th>
                <th className="text-center">Product Description</th>


                {getActiveRow2Fields().map(field => (
                  <th key={field.title} className="text-center" >
                    {field.title}
                  </th>
                ))}

                {printSetting?.setting_details.hsnColumn == true && (
                  <>
                    {orderPrintById.cart.gst_amt != 0 ? (
                      <th className="text-center">HSN/SAC</th>
                    ) : (
                      ""
                    )}
                  </>
                )}

                <th
                  className="text-center"
                  colSpan={printSetting?.setting_details.hsnColumn == true ? 1 : 2}
                >
                  Qty/Unit
                </th>

                {printSetting?.setting_details.rate == true && (
                  <>
                    <th
                      className="without_price_check"
                      colSpan={printSetting?.setting_details.discountColumn == true ? 1 : 2}
                    >
                      Rate
                    </th>
                    {printSetting?.setting_details.discountColumn == true && (
                      <th className="text-center">Dis(%)</th>
                    )}
                    {printSetting?.setting_details.gstColumn == true && (
                      <>
                        {orderPrintById.cart.gst_amt != 0 ? (
                          <th className="text-center">GST(%)</th>
                        ) : (
                          ""
                        )}
                      </>
                    )}
                    <th
                      className="without_price_check"
                      colSpan={
                        orderPrintById.cart.gst_amt != 0 || printSetting?.setting_details.gstColumn == true
                          ? 4
                          : 3
                      }
                    >
                      Amount
                    </th>
                  </>
                )}
              </tr>

              {orderPrintById?.items?.length ? (
                <>
                  {orderPrintById.items.map((item, index) => {
                    const customFields = matchedProductFields[item.id] || {};

                    // Row 1: inside description
                    const fieldsRow1 = Object.entries(customFields).filter(([title]) =>
                      productCustomOrderPdfViewById.some(
                        f =>
                          f.title === title &&
                          f.print_or_not === 1 &&
                          (f.product_feild_row_column === 1 || !f.product_feild_row_column)
                      )
                    );

                    // Row 2: for dynamic columns
                    const row2FieldMap = new Map(
                      productCustomOrderPdfViewById
                        .filter(f => f.product_feild_row_column === 2 && f.print_or_not === 1)
                        .map(f => [f.title, customFields[f.title] || ""])
                    );

                    return (
                      <React.Fragment key={index}>
                        <tr>
                          <td className="text-center srno">
                            <strong>{index + 1}</strong>
                          </td>

                          <td
                            className="model"
                            style={{ position: "relative", wordBreak: "break-word" }}
                          >
                            {item.item_product_name}
                            {item.item_product_code && `-${item.item_product_code}`}
                            <br />
                            {item.item_product_description && (
                              <span
                                dangerouslySetInnerHTML={{
                                  __html: `${item.item_product_description}<br/>`,
                                }}
                              />
                            )}

                            {printSetting?.setting_details.product_custom_feilds && fieldsRow1.map(([title, value]) => {
                              if (
                                value != "00:00:00" &&
                                value != null &&
                                value != "0000-00-00 00:00:00" &&
                                value != "0000-00-00" &&
                                value != "0" &&
                                value != undefined
                              ) {
                                return (
                                  <span key={title}>
                                    <b>{title} :</b> {value}
                                    <br />
                                  </span>
                                );
                              }
                              return null;
                            })}
                          </td>

                          {(() => {
                            const activeRow2Fields = getActiveRow2Fields();

                            return activeRow2Fields.map(field => {
                              const value = customFields[field.title];
                              const displayValue =
                                value && value !== "0" && value !== "00:00:00" && value !== "0000-00-00"
                                  ? value
                                  : "";

                              return (
                                <td
                                  key={field.title}
                                  className="text-center model"
                                >
                                  {displayValue}
                                </td>
                              );
                            });
                          })()}

                          {printSetting?.setting_details.hsnColumn == true && (
                            <>
                              {orderPrintById.cart.gst_amt != 0 ? (
                                <td className="text-right">{item.item_hsn_code}</td>
                              ) : (
                                ""
                              )}
                            </>
                          )}

                          <td
                            className="text-right without_price_check"
                            colSpan={printSetting?.setting_details.hsnColumn == true ? 1 : 2}
                          >
                            {item.item_qty} / {item.item_unit_name}
                          </td>

                          {printSetting?.setting_details.rate == true && (
                            <>
                              <td
                                className="text-right"
                                colSpan={printSetting?.setting_details.discountColumn == true ? 1 : 2}
                              >
                                {item.item_rate !== undefined && item.item_rate !== null
                                  ? `${currency.find(c => c.id === item.currency_id)?.symbol || "₹"} ` +
                                  formatNumber(item.item_rate, 2)
                                  : `${currency.find(c => c.id === item.currency_id)?.symbol || "₹"} ` + "0"}
                              </td>

                              {printSetting?.setting_details.discountColumn == true && (
                                <td className="text-right">
                                  {item.item_discount_pct !== undefined && item.item_discount_pct !== null
                                    ? formatNumber(item.item_discount_pct, 2)
                                    : "0"}
                                </td>
                              )}

                              {printSetting?.setting_details.gstColumn == true && (
                                <>
                                  {orderPrintById.cart.gst_amt != 0 ? (
                                    <td className="text-right without_price_check">
                                      {item.item_gst !== undefined && item.item_gst !== null
                                        ? formatNumber(item.item_gst, 2)
                                        : "0"}
                                    </td>
                                  ) : (
                                    ""
                                  )}
                                </>
                              )}

                              <td
                                className="text-right without_price_check"
                                colSpan={
                                  orderPrintById.cart.gst_amt != 0 ||
                                    printSetting?.setting_details.gstColumn == true
                                    ? 4
                                    : 3
                                }
                              >
                                {item.item_total && item.item_gst !== undefined
                                  ? `${currency.find(c => c.id === orderPrintById?.cart.currency_id)?.symbol || "₹"} ` +
                                  formatNumber(item.item_total, 2)
                                  : `${currency.find(c => c.id === orderPrintById?.cart.currency_id)?.symbol || "₹"} ` + "0"}
                              </td>
                            </>
                          )}
                        </tr>
                      </React.Fragment>
                    );
                  })}

                  {Array.from({
                    length: Math.max(0, 10 - (orderPrintById.items?.length || 0)),
                  }).map((_, blankIndex) => {
                    const activeRow2Fields = getActiveRow2Fields();

                    return (
                      <tr key={`blank-${blankIndex}`}>
                        <td className="text-center srno"></td>
                        <td className="model"></td>

                        {activeRow2Fields.map(field => (
                          <td key={field.title} className="text-center model"></td>
                        ))}

                        {printSetting?.setting_details.hsnColumn == true && (
                          <>{orderPrintById.cart.gst_amt != 0 ? <td className="text-right"></td> : null}</>
                        )}

                        <td
                          className="text-right without_price_check"
                          colSpan={printSetting?.setting_details.hsnColumn == true ? 1 : 2}
                        ></td>

                        {printSetting?.setting_details.rate && (
                          <>
                            <td
                              className="text-right"
                              colSpan={printSetting?.setting_details.discountColumn == true ? 1 : 2}
                            ></td>
                            {printSetting?.setting_details.discountColumn == true && <td className="text-right"></td>}
                            {printSetting?.setting_details.gstColumn == true && (
                              <>{orderPrintById.cart.gst_amt != 0 ? <td className="text-right without_price_check"></td> : null}</>
                            )}
                            <td
                              className="text-right without_price_check"
                              colSpan={
                                orderPrintById.cart.gst_amt != 0 ||
                                  printSetting?.setting_details.gstColumn == true
                                  ? 4
                                  : 3
                              }
                            ></td>
                          </>
                        )}
                      </tr>
                    );
                  })}
                </>
              ) : (
                /* === NO ITEMS: 10 BLANK ROWS === */
                Array.from({ length: 10 }).map((_, blankIndex) => {
                  const activeRow2Fields = getActiveRow2Fields();

                  return (
                    <tr key={`blank-${blankIndex}`}>
                      <td className="text-center srno"></td>
                      <td className="model"></td>

                      {activeRow2Fields.map(field => (
                        <td key={field.title} className="text-center model"></td>
                      ))}

                      {printSetting?.setting_details.hsnColumn == true && (
                        <>{orderPrintById.cart.gst_amt != 0 ? <td className="text-right"></td> : null}</>
                      )}

                      <td
                        className="text-right without_price_check"
                        colSpan={printSetting?.setting_details.hsnColumn == true ? 1 : 2}
                      ></td>

                      {printSetting?.setting_details.rate == true && (
                        <>
                          <td
                            className="text-right"
                            colSpan={printSetting?.setting_details.discountColumn == true ? 1 : 2}
                          ></td>
                          {printSetting?.setting_details.discountColumn == true && <td className="text-right"></td>}
                          {printSetting?.setting_details.gstColumn == true && (
                            <>{orderPrintById.cart.gst_amt != 0 ? <td className="text-right without_price_check"></td> : null}</>
                          )}
                          <td
                            className="text-right without_price_check"
                            colSpan={
                              orderPrintById.cart.gst_amt != 0 ||
                                printSetting?.setting_details.gstColumn == true
                                ? 4
                                : 3
                            }
                          ></td>
                        </>
                      )}
                    </tr>
                  );
                })
              )}

              <tr style={{ backgroundColor: `${dynamicColor}` }}>
                <td></td>
                {printSetting?.setting_details.hsnColumn == true && <td></td>}

                {getActiveRow2Fields().map(field => (
                  <th key={field.title} className="text-center"></th>
                ))}

                <td className="without_price_check text-right" colSpan={printSetting?.setting_details.hsnColumn == true ? 1 : 2} >
                  <strong>Total</strong>
                </td>


                <td className="without_price_check text-right">
                  <strong>{qtyCount}</strong>
                </td>

                {printSetting?.setting_details.rate == true && <>

                  <td className="without_price_check" colSpan={printSetting?.setting_details.discountColumn == true ? 1 : 2}></td>
                  {printSetting?.setting_details.discountColumn == true && <td></td>}

                  {orderPrintById.cart.gst_amt ? (
                    <>
                      {printSetting?.setting_details.gstColumn == true && <td></td>}
                      <td className="without_price_check"></td>
                    </>
                  ) : (
                    ""
                  )}
                </>}

              </tr>
              <tr>
                <td colSpan={totalColumns} style={{ padding: 0 }}>
                  <table
                    style={{
                      padding: 0,
                      margin: 0,
                      width: "100%",
                      backgroundColor: "transparent",
                    }}
                    ref={(el) => {
                      if (el) {
                        el.style.setProperty("width", "100%", "important");
                        el.style.setProperty("margin", "0", "important");
                        el.style.setProperty("border", "0px", "important");
                      }
                    }}
                  >
                    <tbody>
                      <tr>
                        <td
                          className="without_price_check"
                          rowSpan={printSetting?.setting_details.rate == true ? 7 : 1}
                          colSpan={printSetting?.setting_details.rate == true ? 1 : 3}
                          style={{
                            verticalAlign: "top",
                            border: "0px",
                            padding: "0px",
                            maxWidth: printSetting?.setting_details.rate == true ? "68%" : "100%",
                            width: printSetting?.setting_details.rate == true ? "68%" : "100%",
                          }}
                        >
                          {printSetting?.setting_details.bankDetails == true && <><b>
                            <p style={{ paddingInline: "5px", margin: "0" }}>
                              {orderPrintById?.companyDetail.bank_detail ? (
                                <SafeHtml
                                  htmlContent={
                                    orderPrintById?.companyDetail.bank_detail
                                  }
                                />
                              ) : (
                                " "
                              )}
                            </p>
                          </b></>}

                          <hr
                            style={{
                              border: "none",
                              borderTop: "1px solid #000000",
                              margin: "0",
                            }}
                          />
                          <div style={{ paddingInline: "5px" }}>
                            {printSetting?.setting_details.rate == true && orderPrintById?.cart.total_amt != 0 &&
                              orderPrintById?.cart.total_amt != null &&
                              orderPrintById?.cart.total_amt != undefined ? (
                              <>
                                <b>Grand Total In Words</b> :{" "}
                                {grandTotalInWords}
                              </>
                            ) : (
                              ""
                            )}
                            <br />
                            {printSetting?.setting_details.rate == true && printSetting?.setting_details.gstColumn && <>{orderPrintById.cart.gst_amt != 0 ? (
                              <>
                                <b>GST Total In Words</b> :{" "}
                                <span>{gstTotalInWords}</span>
                                <br />
                              </>
                            ) : (
                              ""
                            )}</>}

                            {(Number(orderPrintById.cart.type) == 3 || Number(orderPrintById.cart.type) == 4) && printSetting?.setting_details.closingBalance && printSetting?.setting_details.rate == true &&
                              <>
                                <b >Closing Balance :</b>{" "}
                                {orderPrintById?.cart.to_customer_id && contactDetail && (
                                  <span style={{
                                    color: contactDetail?.closing_balance > 0 ? "green" :
                                      contactDetail?.closing_balance < 0 ? "red" : "black"
                                  }}>
                                    {(Math.abs(contactDetail?.closing_balance || 0) as number).toFixed(2)} {contactDetail?.closing_balance > 0 ? "(Cr)" : "(Dr)"}
                                  </span>
                                )}
                                <br />
                              </>}
                            {orderPrintById.cart.cart_remark.length > 0 && <>

                              <b style={{ width: "400px" }}>Remarks</b> :{" "}
                              <span
                                style={{
                                  maxWidth: "400px",
                                  display: "inline-flex",
                                }}
                              >
                                {orderPrintById.cart.cart_remark}
                              </span>
                            </>}


                          </div>

                        </td>


                        {printSetting?.setting_details.rate == true && <>

                          <td
                            className="text-right font-13"
                            style={{ borderTop: "0" }}
                          >
                            <strong>Total</strong>
                          </td>
                          <td
                            className="text-right font-13"
                            style={{ borderTop: "0", borderRight: "0px" }}
                          >
                            <strong>
                              {orderPrintById?.cart.total_amt
                                ? `${currency.find(
                                  (curr) =>
                                    curr.id ===
                                    orderPrintById?.cart.currency_id
                                )?.symbol || "₹"
                                } ` +
                                formatNumber(orderPrintById?.cart.total_amt, 2)
                                : `${currency.find(
                                  (curr) =>
                                    curr.id ===
                                    orderPrintById?.cart.currency_id
                                )?.symbol || "₹"
                                } ` + "0"}
                            </strong>
                          </td>
                        </>}
                      </tr>

                      {printSetting?.setting_details.rate == true && (() => {
                        const rowsData = [
                          {
                            key: 'packing',
                            label: 'Packing charge',
                            value: orderPrintById?.cart.packing_forwarding_charge,
                            condition: orderPrintById?.cart.packing_forwarding_charge > 0
                          },
                          {
                            key: 'transport',
                            label: 'Transport charge',
                            value: orderPrintById?.cart.transport_charge,
                            condition: orderPrintById?.cart.transport_charge > 0
                          },
                          {
                            key: 'taxable',
                            label: 'Total Taxable Amount',
                            value: orderPrintById?.cart.taxable_amt || 0,
                            condition: true
                          },
                          {
                            key: 'gst',
                            label: orderPrintById?.cart.state_id != orderPrintById?.companyDetail.state_id ? 'IGST' : 'CGST',
                            value: orderPrintById?.cart.state_id != orderPrintById?.companyDetail.state_id
                              ? orderPrintById?.cart.gst_amt
                              : orderPrintById?.cart.gst_amt / 2,
                            condition: orderPrintById?.cart.gst_amt > 0 && printSetting?.setting_details.gstColumn == true
                          },
                          {
                            key: 'sgst',
                            label: 'SGST',
                            value: orderPrintById?.cart.gst_amt / 2,
                            condition: orderPrintById?.cart.state_id == orderPrintById?.companyDetail.state_id &&
                              orderPrintById?.cart.gst_amt > 0 &&
                              printSetting?.setting_details.gstColumn == true
                          },
                          {
                            key: 'tcs',
                            label: 'TCS',
                            value: orderPrintById?.cart.tcs_amt,
                            condition: orderPrintById?.cart.tcs_amt > 0
                          }
                        ];

                        const activeRows = rowsData.filter(row => row.condition);

                        const totalRows = 6;
                        const blankRowsNeeded = totalRows - activeRows.length;

                        return (
                          <>
                            {activeRows.map((row) => (
                              <tr key={row.key}>
                                <td className="text-right without_price_check">
                                  <strong>{row.label}</strong>
                                </td>
                                <td
                                  className="text-right font-13 without_price_check"
                                  style={{ borderRight: "0px" }}
                                >
                                  {`${currency.find(
                                    (curr) => curr.id === orderPrintById?.cart.currency_id
                                  )?.symbol || "₹"
                                    } ${formatNumber(row.value, 2)}`}
                                </td>
                              </tr>
                            ))}

                            {Array.from({ length: blankRowsNeeded }).map((_, index) => (
                              <tr key={`blank-${index}`}>
                                <td className="text-right without_price_check"></td>
                                <td
                                  className="text-right font-13 without_price_check"
                                  style={{ borderRight: "0px" }}
                                ></td>
                              </tr>
                            ))}

                            <tr className="without_price_check">
                              <td
                                rowSpan={1}
                                style={{ borderLeft: "0px", borderTop: "0px" }}
                              ></td>
                              <td className="text-right">
                                <strong>Round Off</strong>
                              </td>
                              <td
                                className="text-right"
                                style={{ borderRight: "0px" }}
                              >
                                {`${currency.find(
                                  (curr) => curr.id === orderPrintById?.cart.currency_id
                                )?.symbol || "₹"
                                  } ${formatNumber(orderPrintById?.cart.round_off || 0, 2)}`}
                              </td>
                            </tr>
                          </>
                        );
                      })()}
                      <tr className="without_price_check">
                        <td rowSpan={1} style={{ border: "0px" }}>
                          {printSetting?.setting_details.note == true &&
                            <b>
                              Note : {orderPrintById?.cart.cart_note}
                            </b>
                          }

                        </td>

                        {printSetting?.setting_details.rate == true && <>
                          <td
                            className="text-right"
                            style={{
                              fontSize: "16px",
                              borderBottom: "0px",
                            }}
                          >
                            <strong>Grand Total</strong>
                          </td>
                          <td
                            className="text-right"
                            style={{
                              fontSize: "15px",
                              borderBottom: "0px",
                              borderRight: "0px",
                            }}
                          >
                            <strong>
                              {orderPrintById?.cart.grand_total
                                ? `${currency.find(
                                  (curr) =>
                                    curr.id ===
                                    orderPrintById?.cart.currency_id
                                )?.symbol || "₹"
                                } ` +
                                formatNumber(
                                  orderPrintById?.cart.grand_total,
                                  2
                                )
                                : `${currency.find(
                                  (curr) =>
                                    curr.id ===
                                    orderPrintById?.cart.currency_id
                                )?.symbol || "₹"
                                } ` + "0"}
                            </strong>
                          </td>
                        </>}
                      </tr>
                      {printSetting?.setting_details.rate && printSetting?.setting_details.hsnSummery == true && printSetting?.setting_details.gstColumn == true && <>
                        {showGstSummary ? (
                          <>
                            <tr style={{ border: "0px" }}>
                              <td
                                colSpan={totalColumns}
                                style={{ padding: "0", border: "0px" }}
                              >
                                <table
                                  style={{
                                    borderCollapse: "collapse",
                                    width: "100%",
                                    border: "0px"
                                  }}
                                >
                                  <thead style={{ border: "0px" }}>
                                    <tr>
                                      <td rowSpan={2}>
                                        <b>HSN/SAC</b>
                                      </td>
                                      <td rowSpan={2} className="text-center">
                                        <b>Taxable Value</b>
                                      </td>

                                      {state_id == cart_state_id ? (
                                        <>
                                          <td colSpan={2} className="text-center">
                                            <b>CGST</b>
                                          </td>
                                          <td colSpan={2} className="text-center">
                                            <b>SGST</b>
                                          </td>
                                        </>
                                      ) : (
                                        <td colSpan={2} className="text-center">
                                          <b>IGST</b>
                                        </td>
                                      )}

                                      <td rowSpan={2} className="text-center">
                                        <b>Total Tax Amount</b>
                                      </td>
                                    </tr>

                                    <tr>
                                      {state_id == cart_state_id ? (
                                        <>
                                          <td className="text-center">
                                            <b>Rate</b>
                                          </td>
                                          <td className="text-center">
                                            <b>Amount</b>
                                          </td>
                                          <td className="text-center">
                                            <b>Rate</b>
                                          </td>
                                          <td className="text-center">
                                            <b>Amount</b>
                                          </td>
                                        </>
                                      ) : (
                                        <>
                                          <td className="text-center">
                                            <b>Rate</b>
                                          </td>
                                          <td className="text-center">
                                            <b>Amount</b>
                                          </td>
                                        </>
                                      )}
                                    </tr>
                                  </thead>

                                  <tbody>
                                    {Object.values(groupedItems).map(
                                      (group: any, index: number) => {
                                        const taxRate = Number(group.item_gst);
                                        const taxable = Number(group.item_total);
                                        const isSameState =
                                          state_id == cart_state_id;

                                        const halfRate = taxRate / 2;
                                        const cgstAmount = isSameState
                                          ? (taxable * halfRate) / 100
                                          : 0;
                                        const sgstAmount = isSameState
                                          ? (taxable * halfRate) / 100
                                          : 0;
                                        const igstAmount = !isSameState
                                          ? (taxable * taxRate) / 100
                                          : 0;
                                        const totalTax =
                                          cgstAmount + sgstAmount + igstAmount;

                                        return (
                                          <tr key={index}>
                                            <td className="text-left">
                                              {group.item_hsn_code}
                                            </td>
                                            <td className="text-right">
                                              {`${currency.find(
                                                (curr) =>
                                                  curr.id ===
                                                  orderPrintById?.cart
                                                    .currency_id
                                              )?.symbol || "₹"
                                                }`}

                                              {taxable.toFixed(2)}
                                            </td>

                                            {isSameState ? (
                                              <>
                                                <td className="text-center">
                                                  {halfRate}%
                                                </td>
                                                <td className="text-right">
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ==
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}
                                                  {cgstAmount.toFixed(2)}
                                                </td>
                                                <td className="text-center">
                                                  {halfRate}%
                                                </td>
                                                <td className="text-right">
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ==
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}
                                                  {sgstAmount.toFixed(2)}
                                                </td>
                                              </>
                                            ) : (
                                              <>
                                                <td className="text-center">
                                                  {taxRate}%
                                                </td>
                                                <td className="text-right">
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ==
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}
                                                  {igstAmount.toFixed(2)}
                                                </td>
                                              </>
                                            )}

                                            <td className="text-right">
                                              {`${currency.find(
                                                (curr) =>
                                                  curr.id ==
                                                  orderPrintById?.cart
                                                    .currency_id
                                              )?.symbol || "₹"
                                                }`}
                                              {totalTax.toFixed(2)}
                                            </td>
                                          </tr>
                                        );
                                      }
                                    )}

                                    {hasPackingChargeWithHsn &&
                                      (() => {
                                        const taxable = Number(
                                          orderPrintById?.cart
                                            .packing_forwarding_charge
                                        );
                                        const staticHsn =
                                          PACKING_FORWARDING_CHARGE_HSN_CODE;
                                        const staticGstRate =
                                          PACKING_FORWARDING_CHARGE_GST;
                                        const isSameState =
                                          state_id == cart_state_id;

                                        const halfRate = staticGstRate / 2;
                                        const cgstAmount = isSameState
                                          ? (taxable * halfRate) / 100
                                          : 0;
                                        const sgstAmount = isSameState
                                          ? (taxable * halfRate) / 100
                                          : 0;
                                        const igstAmount = !isSameState
                                          ? (taxable * staticGstRate) / 100
                                          : 0;
                                        const totalTax =
                                          cgstAmount + sgstAmount + igstAmount;

                                        return (
                                          <tr>
                                            <td className="text-left">
                                              {staticHsn}
                                            </td>
                                            <td className="text-right">
                                              {`${currency.find(
                                                (curr) =>
                                                  curr.id ===
                                                  orderPrintById?.cart
                                                    .currency_id
                                              )?.symbol || "₹"
                                                }`}
                                              {taxable.toFixed(2)}
                                            </td>

                                            {isSameState ? (
                                              <>
                                                <td className="text-center">
                                                  {halfRate}%
                                                </td>
                                                <td className="text-right">
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ===
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}
                                                  {cgstAmount.toFixed(2)}
                                                </td>
                                                <td className="text-center">
                                                  {halfRate}%
                                                </td>
                                                <td className="text-right">
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ===
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}
                                                  {sgstAmount.toFixed(2)}
                                                </td>
                                              </>
                                            ) : (
                                              <>
                                                <td className="text-center">
                                                  {staticGstRate}%
                                                </td>
                                                <td className="text-right">
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ===
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}
                                                  {igstAmount.toFixed(2)}
                                                </td>
                                              </>
                                            )}

                                            <td className="text-right">
                                              {`${currency.find(
                                                (curr) =>
                                                  curr.id ===
                                                  orderPrintById?.cart
                                                    .currency_id
                                              )?.symbol || "₹"
                                                }`}
                                              {totalTax.toFixed(2)}
                                            </td>
                                          </tr>
                                        );
                                      })()}

                                    {hasTransportChargeWithHsn &&
                                      (() => {
                                        const taxable = Number(
                                          orderPrintById?.cart.transport_charge
                                        );
                                        const staticHsn =
                                          TRANSPORT_CHARGE_HSN_CODE;
                                        const staticGstRate =
                                          TRANSPORT_CHARGE__GST;
                                        const isSameState =
                                          state_id == cart_state_id;

                                        const halfRate = staticGstRate / 2;
                                        const cgstAmount = isSameState
                                          ? (taxable * halfRate) / 100
                                          : 0;
                                        const sgstAmount = isSameState
                                          ? (taxable * halfRate) / 100
                                          : 0;
                                        const igstAmount = !isSameState
                                          ? (taxable * staticGstRate) / 100
                                          : 0;
                                        const totalTax =
                                          cgstAmount + sgstAmount + igstAmount;

                                        return (
                                          <tr>
                                            <td className="text-left">
                                              {staticHsn}
                                            </td>
                                            <td className="text-right">
                                              {`${currency.find(
                                                (curr) =>
                                                  curr.id ===
                                                  orderPrintById?.cart
                                                    .currency_id
                                              )?.symbol || "₹"
                                                }`}
                                              {taxable.toFixed(2)}
                                            </td>

                                            {isSameState ? (
                                              <>
                                                <td className="text-center">
                                                  {halfRate}%
                                                </td>
                                                <td className="text-right">
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ===
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}
                                                  {cgstAmount.toFixed(2)}
                                                </td>
                                                <td className="text-center">
                                                  {halfRate}%
                                                </td>
                                                <td className="text-right">
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ===
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}
                                                  {sgstAmount.toFixed(2)}
                                                </td>
                                              </>
                                            ) : (
                                              <>
                                                <td className="text-center">
                                                  {staticGstRate}%
                                                </td>
                                                <td className="text-right">
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ===
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}
                                                  {igstAmount.toFixed(2)}
                                                </td>
                                              </>
                                            )}

                                            <td className="text-right">
                                              {`${currency.find(
                                                (curr) =>
                                                  curr.id ===
                                                  orderPrintById?.cart
                                                    .currency_id
                                              )?.symbol || "₹"
                                                }`}
                                              {totalTax.toFixed(2)}
                                            </td>
                                          </tr>
                                        );
                                      })()}

                                    {(hasHsnItems ||
                                      hasPackingChargeWithHsn ||
                                      hasTransportChargeWithHsn) && (
                                        <tr>
                                          <td className="text-left">
                                            <b>Total</b>
                                          </td>
                                          <td className="text-right">
                                            <b>
                                              {orderPrintById?.cart.taxable_amt
                                                ? `${currency.find(
                                                  (curr) =>
                                                    curr.id ===
                                                    orderPrintById?.cart
                                                      .currency_id
                                                )?.symbol || "₹"
                                                } ` +
                                                formatNumber(
                                                  orderPrintById?.cart
                                                    .taxable_amt,
                                                  2
                                                )
                                                : ""}
                                            </b>
                                          </td>

                                          {state_id == cart_state_id ? (
                                            <>
                                              <td className="text-right"></td>
                                              <td className="text-right">
                                                <b>
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ===
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}{" "}
                                                  {formatNumber(
                                                    orderPrintById?.cart.gst_amt /
                                                    2,
                                                    2
                                                  )}
                                                </b>
                                              </td>
                                              <td className="text-right"></td>
                                              <td className="text-right">
                                                <b>
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ===
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}{" "}
                                                  {formatNumber(
                                                    orderPrintById?.cart.gst_amt /
                                                    2,
                                                    2
                                                  )}
                                                </b>
                                              </td>
                                            </>
                                          ) : (
                                            <>
                                              <td className="text-right"></td>
                                              <td className="text-right">
                                                <b>
                                                  {`${currency.find(
                                                    (curr) =>
                                                      curr.id ===
                                                      orderPrintById?.cart
                                                        .currency_id
                                                  )?.symbol || "₹"
                                                    }`}{" "}
                                                  {formatNumber(
                                                    orderPrintById?.cart.gst_amt,
                                                    2
                                                  )}
                                                </b>
                                              </td>
                                            </>
                                          )}

                                          <td className="text-right">
                                            <b>
                                              {`${currency.find(
                                                (curr) =>
                                                  curr.id ===
                                                  orderPrintById?.cart.currency_id
                                              )?.symbol || "₹"
                                                }`}{" "}
                                              {formatNumber(
                                                orderPrintById?.cart.gst_amt,
                                                2
                                              )}
                                            </b>
                                          </td>
                                        </tr>
                                      )}
                                  </tbody>
                                </table>
                              </td>
                            </tr>
                          </>
                        ) : (
                          ""
                        )}</>}


                      <tr
                        className="without_price_check"
                        style={{ border: "0px", paddingBottom: "50px", pageBreakInside: "avoid" }}
                      >
                        <td
                          rowSpan={1}
                          style={{
                            borderTop: "1px solid #808080",
                            paddingTop: "5px",
                            borderBottom: "0px",
                            borderInline: "0px",
                          }}
                        >
                          {printSetting?.setting_details.termsCondition == true && <><span className="font-13">
                            <b>Terms & Condition : </b>
                          </span>
                            <p className="font-13">
                              {orderPrintById?.cart.cart_terms_and_condition ? (
                                <SafeHtml
                                  htmlContent={
                                    orderPrintById?.cart.cart_terms_and_condition
                                  }
                                />
                              ) : (
                                " "
                              )}
                            </p></>}

                        </td>
                        <td
                          colSpan={2}
                          style={{
                            borderTop: "1px solid #808080",
                            paddingTop: "5px",
                            borderBottom: "0px",
                            borderInline: "0px",
                            textAlign: "right",
                            verticalAlign: "top",
                          }}
                        >


                          {printSetting?.setting_details.signSignatory == true && <><div
                            style={{
                              display: "flex",
                              flexDirection: "column",
                              alignItems: "flex-end",
                            }}
                          >
                            <p style={{ margin: "0", padding: "0" }}>
                              For, {orderPrintById?.companyDetail.company_name}
                            </p>
                            <p
                              style={{
                                margin: "0",
                                padding: "0",
                                paddingBottom: orderPrintById?.companyDetail
                                  .company_sign
                                  ? "10px"
                                  : "0px",
                                paddingTop: orderPrintById?.companyDetail
                                  .company_sign
                                  ? "10px"
                                  : "0px",
                                marginBottom: orderPrintById?.companyDetail
                                  .company_sign
                                  ? "0px"
                                  : "100px",
                              }}
                            >
                              {orderPrintById?.companyDetail.company_sign ? (
                                <img
                                  style={{
                                    width: "100px",
                                    padding: "0",
                                  }}
                                  src={
                                    orderPrintById?.companyDetail.company_sign
                                  }
                                  alt="Company Signature"
                                />
                              ) : (
                                ""
                              )}
                            </p>
                            <span>(Authorized Signatory)</span>
                          </div></>}

                        </td>
                      </tr>
                    </tbody>
                  </table>
                </td>
              </tr>

              {
                customOrderPdfViewById
                  .filter(
                    (field) =>
                      field.print_or_not === 1 &&
                      (field.data_type === 11 || field.data_type === 12) &&
                      field.display_order > 0
                  )
                  .sort((a, b) => a.display_order - b.display_order)
                  .map((field) => {
                    const [title, value] =
                      Object.entries(matchedCartFields).find(
                        ([t]) => t === field.title
                      ) || [];

                    if (
                      !value ||
                      value === "00:00:00" ||
                      value === null ||
                      value === "0000-00-00 00:00:00" ||
                      value === "0000-00-00" ||
                      value === "0" ||
                      value === undefined ||
                      value.trim() === ""
                    ) {
                      return null;
                    }

                    if (field.data_type === 11 && printSetting?.setting_details.pageText == true) {
                      return (
                        <tr
                          key={title}
                          style={{
                            pageBreakBefore: "always",
                            pageBreakAfter: "always",
                          }}
                        >
                          <td colSpan={totalColumns} style={{ padding: "10px 5px" }}>
                            <div style={{ marginTop: "6px" }}>
                              <SafeHtml htmlContent={value} />
                            </div>
                          </td>
                        </tr>
                      );
                    } else if (field.data_type === 12 && printSetting?.setting_details.pageURL == true) {

                      return (
                        <tr
                          key={title}
                          style={{
                            backgroundImage: `url(${value || "about:blank"})`,
                            backgroundSize: "contain",
                            backgroundRepeat: "no-repeat",
                            backgroundPosition: "center",
                            height: "calc(810px)",
                            overflow: "hidden",
                            pageBreakInside: "avoid",
                            pageBreakBefore: "always",
                            boxSizing: "border-box",
                            border: "0px"
                          }}
                          onError={(e) => {
                            console.error(`Failed to load background image: ${value}`);
                          }}
                        >
                          <td
                            colSpan={totalColumns}
                            style={{
                              height: "100%",
                              padding: "10px 5px",
                              background: "transparent",
                              border: "0px"

                            }}
                          ></td>
                        </tr>
                      );
                    }
                    return null;
                  })
              }
            </tbody>

            {printSetting?.setting_details.footerImage == true && <> <tfoot >
              <tr >
                <td
                  colSpan={totalColumns}
                  className="text-center p-0"
                  style={{ padding: "0 !!important" }}
                >
                  {orderPrintById?.companyDetail.footer_img ? (
                    <img
                      style={{
                        width: "99.5%",
                        padding: "0px",
                        border: "1px solid black",
                        borderTop: "0px",
                        borderRight: "0px",
                        borderLeft: "0px"
                      }}
                      src={orderPrintById?.companyDetail.footer_img}
                      alt=""

                    />
                  ) : (
                    ""
                  )}
                </td>
              </tr>
            </tfoot></>}

          </table>
        </div>
      </div>

      <div className="print-setting" style={{ position: "absolute", top: "0", right: "0" }}>
        <button className="icons " onClick={openPrintSetting} title="Print setting">
          <span className="text-white">
            <svg xmlns="http://www.w3.org/2000/svg" height="26px" viewBox="0 -960 960 960" width="26px" fill="#000"><path d="m370-80-16-128q-13-5-24.5-12T307-235l-119 50L78-375l103-78q-1-7-1-13.5v-27q0-6.5 1-13.5L78-585l110-190 119 50q11-8 23-15t24-12l16-128h220l16 128q13 5 24.5 12t22.5 15l119-50 110 190-103 78q1 7 1 13.5v27q0 6.5-2 13.5l103 78-110 190-118-50q-11 8-23 15t-24 12L590-80H370Zm70-80h79l14-106q31-8 57.5-23.5T639-327l99 41 39-68-86-65q5-14 7-29.5t2-31.5q0-16-2-31.5t-7-29.5l86-65-39-68-99 42q-22-23-48.5-38.5T533-694l-13-106h-79l-14 106q-31 8-57.5 23.5T321-633l-99-41-39 68 86 64q-5 15-7 30t-2 32q0 16 2 31t7 30l-86 65 39 68 99-42q22 23 48.5 38.5T427-266l13 106Zm42-180q58 0 99-41t41-99q0-58-41-99t-99-41q-59 0-99.5 41T342-480q0 58 40.5 99t99.5 41Zm-2-140Z" /></svg>

          </span>
        </button>

        {!MobileToken && <>
          <button className="icons " onClick={openPdf} title="download PDF">
            <span className="text-white">
              <svg
                height="28px"
                viewBox="0 -960 960 960"
                width="28px"
                fill="#000"
              >
                <path d="M480-320 280-520l56-58 104 104v-326h80v326l104-104 56 58-200 200ZM240-160q-33 0-56.5-23.5T160-240v-120h80v120h480v-120h80v120q0 33-23.5 56.5T720-160H240Z" />
              </svg>
            </span>
          </button>
          <button className="icons" onClick={shareWhatsapp} title="share in whatsapp">
            <span style={{ color: "black" }}>
              <i
                className="bi bi-whatsapp"
                style={{ fontSize: "22px" }}
              ></i>

            </span>
          </button>
        </>}

      </div>

      {isPrintSettingShow && printSetting && (
        <PrintSettingModal
          show={isPrintSettingShow}
          setShow={setIsPrintSettingShow}
          onHide={() => setIsPrintSettingShow(false)}
          handleSubmit={() => {
            setIsLoadingAfterUpdate(true);

            if (orderPrintById?.cart?.type && dynamicViewFormate) {
              fetchprintSetting(
                setPrintSetting,
                Number(orderPrintById.cart.type),
                dynamicViewFormate,
                MobileToken,
                getID,
              ).then(() => {
                fetchOrderByForPrintIdApi(
                  Number(id),
                  setOrderPrintById,
                  MobileToken,
                  getID
                ).then(() => {
                  setTimeout(() => {
                    setIsPrintSettingShow(false);
                    setIsLoadingAfterUpdate(false);
                  }, 1000);
                });
              }).catch(() => {
                setIsLoadingAfterUpdate(false);
                setIsPrintSettingShow(false);
              });
            } else {
              setIsPrintSettingShow(false);
              setIsLoadingAfterUpdate(false);
            }
          }}

          orderType={orderPrintById?.cart.type}
          viewFormate={dynamicViewFormate}
          orderById={printSetting?.setting_details}
          titles={"Create"}
          message={"Please Enter Your Order Details"}
          btn1={"CANCEL"}
          btn2={"Approve"}
        />
      )}
    </div>
  ) : (
    <p className="text-center">Loading...</p>
  );
};

export default OrderPrintViewV1;
